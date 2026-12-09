<?php
require_once '../config/db.php';
require_once 'auth.php';

if (!isLoggedIn()) {
    http_response_code(403);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

header('Content-Type: application/json');

// Auto-migrate schema columns for reserva_notifications if missing
$cols = $pdo->query("SHOW COLUMNS FROM reserva_notifications")->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('category', $cols)) {
    $pdo->exec("ALTER TABLE reserva_notifications ADD COLUMN category VARCHAR(50) DEFAULT 'system'");
}
if (!in_array('title', $cols)) {
    $pdo->exec("ALTER TABLE reserva_notifications ADD COLUMN title VARCHAR(150) DEFAULT NULL");
}
if (!in_array('room_number', $cols)) {
    $pdo->exec("ALTER TABLE reserva_notifications ADD COLUMN room_number VARCHAR(20) DEFAULT NULL");
}
if (!in_array('guest_name', $cols)) {
    $pdo->exec("ALTER TABLE reserva_notifications ADD COLUMN guest_name VARCHAR(100) DEFAULT NULL");
}
if (!in_array('priority', $cols)) {
    $pdo->exec("ALTER TABLE reserva_notifications ADD COLUMN priority VARCHAR(20) DEFAULT 'normal'");
}
if (!in_array('action_url', $cols)) {
    $pdo->exec("ALTER TABLE reserva_notifications ADD COLUMN action_url VARCHAR(255) DEFAULT NULL");
}
if (!in_array('action_type', $cols)) {
    $pdo->exec("ALTER TABLE reserva_notifications ADD COLUMN action_type VARCHAR(50) DEFAULT NULL");
}
if (!in_array('action_label', $cols)) {
    $pdo->exec("ALTER TABLE reserva_notifications ADD COLUMN action_label VARCHAR(100) DEFAULT NULL");
}
if (!in_array('is_pinned', $cols)) {
    $pdo->exec("ALTER TABLE reserva_notifications ADD COLUMN is_pinned TINYINT(1) DEFAULT 0");
}
if (!in_array('is_archived', $cols)) {
    $pdo->exec("ALTER TABLE reserva_notifications ADD COLUMN is_archived TINYINT(1) DEFAULT 0");
}

$action = $_GET['action'] ?? $_POST['action'] ?? 'fetch';
$role = $_SESSION['role'] ?? 'user';
$user_id = $_SESSION['user_id'];

// Helper for relative timestamps matching Philippine time
function formatRelativeTime($datetimeStr) {
    if (!$datetimeStr) return 'Just now • ' . date('g:i A');
    $time = strtotime($datetimeStr);
    $now = time();
    $diff = $now - $time;

    // If notification was just created or slight clock skew (diff < 60s)
    if ($diff < 60) {
        return 'Just now • ' . date('g:i A', $time);
    }
    if ($diff < 3600) {
        $mins = max(1, floor($diff / 60));
        return $mins . ' min' . ($mins > 1 ? 's' : '') . ' ago • ' . date('g:i A', $time);
    }
    if ($diff < 86400) {
        if (date('Y-m-d', $time) === date('Y-m-d', $now)) {
            return 'Today at ' . date('g:i A', $time);
        }
        $hours = floor($diff / 3600);
        return $hours . ' hr' . ($hours > 1 ? 's' : '') . ' ago • ' . date('g:i A', $time);
    }
    if (date('Y-m-d', $time) === date('Y-m-d', strtotime('-1 day', $now))) {
        return 'Yesterday at ' . date('g:i A', $time);
    }
    return date('M j, Y \a\t g:i A', $time);
}

if ($action === 'fetch') {
    $archived = isset($_GET['archived']) && $_GET['archived'] === '1' ? 1 : 0;
    
    // Fetch notifications from database
    if ($role === 'admin') {
        $stmt = $pdo->prepare("SELECT * FROM reserva_notifications WHERE target_role = 'admin' AND is_archived = ? ORDER BY is_pinned DESC, sent_at DESC LIMIT 50");
        $stmt->execute([$archived]);
    } else {
        $stmt = $pdo->prepare("SELECT * FROM reserva_notifications WHERE target_role = 'user' AND user_id = ? AND is_archived = ? ORDER BY is_pinned DESC, sent_at DESC LIMIT 50");
        $stmt->execute([$user_id, $archived]);
    }
    
    $rawNotifications = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // If admin, merge live operational guest requests
    if ($role === 'admin' && $archived === 0) {
        $gReqs = $pdo->query("
            SELECT gr.*, r.room_number, u.name as guest_name 
            FROM reserva_guest_requests gr 
            JOIN reserva_reservations res ON gr.reservation_id = res.id 
            JOIN reserva_rooms r ON res.room_id = r.id 
            JOIN reserva_users u ON gr.user_id = u.id 
            WHERE gr.status IN ('submitted', 'assigned', 'in_progress') 
            ORDER BY gr.created_at DESC LIMIT 10
        ")->fetchAll(PDO::FETCH_ASSOC);

        $liveList = [];
        foreach ($gReqs as $gr) {
            $cat = ($gr['department'] === 'engineering') ? 'maintenance' : (($gr['department'] === 'housekeeping') ? 'housekeeping' : 'guest_request');
            $liveList[] = [
                'id' => 'req_' . $gr['id'],
                'target_role' => 'admin',
                'category' => $cat,
                'title' => $gr['request_type'],
                'message' => $gr['description'] ? $gr['description'] : ("Room RM " . $gr['room_number'] . " — " . $gr['guest_name'] . " submitted " . $gr['request_type'] . " request."),
                'room_number' => 'RM ' . $gr['room_number'],
                'guest_name' => $gr['guest_name'],
                'priority' => $gr['priority'],
                'action_url' => 'requests.php',
                'action_type' => 'view_details',
                'action_label' => 'View Details',
                'sent_at' => $gr['created_at'],
                'is_read' => ($gr['status'] === 'submitted') ? 0 : 1,
                'is_pinned' => 0,
                'is_archived' => 0
            ];
        }
        $rawNotifications = array_merge($liveList, $rawNotifications);
    }

    $formattedList = [];
    $unreadCount = 0;

    foreach ($rawNotifications as $n) {
        if ($n['is_read'] == 0) $unreadCount++;

        // Determine category & default title if empty
        $category = $n['category'] ?? 'system';
        if (empty($category) || $category === 'system') {
            if ($n['type'] === 'new_booking' || $n['type'] === 'confirmation') $category = 'bookings';
            elseif ($n['type'] === 'refund') $category = 'refunds';
            elseif ($n['type'] === 'cancelled') $category = 'checkouts';
            else $category = 'system';
        }

        $title = $n['title'] ?? '';
        if (empty($title)) {
            $titleMap = [
                'guest_request' => 'Guest Service Request',
                'bookings' => 'New Reservation Booking',
                'checkins' => 'Guest Check-in Alert',
                'checkouts' => 'Guest Check-out Processed',
                'housekeeping' => 'Housekeeping Task',
                'maintenance' => 'Maintenance Alert',
                'payments' => 'Payment Transaction',
                'refunds' => 'Refund Request',
                'system' => 'System Notification'
            ];
            $title = $titleMap[$category] ?? 'Hotel Alert';
        }

        // Contextual action default
        $actionUrl = $n['action_url'] ?? '';
        $actionLabel = $n['action_label'] ?? '';
        if (empty($actionUrl)) {
            if ($category === 'guest_request') { $actionUrl = 'requests.php'; $actionLabel = 'View Details'; }
            elseif ($category === 'bookings' || $category === 'checkins' || $category === 'checkouts') { $actionUrl = 'reservations.php'; $actionLabel = 'Open Reservation'; }
            elseif ($category === 'housekeeping') { $actionUrl = 'housekeeping.php'; $actionLabel = 'Assign Staff'; }
            elseif ($category === 'maintenance') { $actionUrl = 'housekeeping.php'; $actionLabel = 'View Maintenance'; }
            elseif ($category === 'payments') { $actionUrl = $role==='admin'?'reservations.php':'transactions.php'; $actionLabel = 'View payment details'; }
            elseif ($category === 'refunds') { $actionUrl = 'refunds.php'; $actionLabel = 'Review Refund'; }
            else { $actionUrl = 'dashboard.php'; $actionLabel = 'View Details'; }
        }

        if($role==='admin' && preg_match('~^(?:\.\./)?user/~',$actionUrl))$actionUrl='reservations.php';
        if($role==='admin' && preg_match('~^(?:\.\./)?transactions(?:\.php)?(?:[?#].*)?$~',$actionUrl))$actionUrl='reservations.php';

        $formattedList[] = [
            'id' => $n['id'],
            'category' => $category,
            'title' => $title,
            'message' => $n['message'],
            'room_number' => $n['room_number'] ?? null,
            'guest_name' => $n['guest_name'] ?? null,
            'priority' => $n['priority'] ?? 'normal',
            'action_url' => $actionUrl,
            'action_label' => $actionLabel,
            'sent_at' => $n['sent_at'],
            'exact_time' => $n['sent_at'] ? date('g:i A', strtotime($n['sent_at'])) : date('g:i A'),
            'relative_time' => formatRelativeTime($n['sent_at']),
            'is_read' => intval($n['is_read']),
            'is_pinned' => intval($n['is_pinned'] ?? 0),
            'is_archived' => intval($n['is_archived'] ?? 0)
        ];
    }

    echo json_encode([
        'success' => true,
        'unread_count' => $unreadCount,
        'notifications' => $formattedList,
        'current_time' => date('g:i A'),
        'server_timestamp' => time()
    ]);
    exit;
}

if ($action === 'mark_read') {
    $id = $_POST['id'] ?? $_GET['id'] ?? null;
    
    if ($id === 'all') {
        if ($role === 'admin') {
            $pdo->exec("UPDATE reserva_notifications SET is_read = 1 WHERE target_role = 'admin'");
            $pdo->exec("UPDATE reserva_guest_requests SET status = 'assigned' WHERE status = 'submitted'");
        } else {
            $stmt = $pdo->prepare("UPDATE reserva_notifications SET is_read = 1 WHERE target_role = 'user' AND user_id = ?");
            $stmt->execute([$user_id]);
        }
    } elseif ($id && str_starts_with($id, 'req_')) {
        $reqId = intval(str_replace('req_', '', $id));
        if ($reqId > 0 && $role === 'admin') {
            $pdo->prepare("UPDATE reserva_guest_requests SET status = 'assigned' WHERE id = ? AND status = 'submitted'")->execute([$reqId]);
        }
    } elseif ($id) {
        if ($role === 'admin') {
            $stmt = $pdo->prepare("UPDATE reserva_notifications SET is_read = 1 WHERE id = ?");
            $stmt->execute([$id]);
        } else {
            $stmt = $pdo->prepare("UPDATE reserva_notifications SET is_read = 1 WHERE id = ? AND user_id = ?");
            $stmt->execute([$id, $user_id]);
        }
    }
    
    echo json_encode(['success' => true]);
    exit;
}

if ($action === 'toggle_pin') {
    $id = $_POST['id'] ?? null;
    if ($id && !str_starts_with($id, 'req_')) {
        $pdo->prepare("UPDATE reserva_notifications SET is_pinned = NOT is_pinned WHERE id = ?")->execute([$id]);
    }
    echo json_encode(['success' => true]);
    exit;
}

if ($action === 'toggle_archive') {
    $id = $_POST['id'] ?? null;
    if ($id && !str_starts_with($id, 'req_')) {
        $pdo->prepare("UPDATE reserva_notifications SET is_archived = NOT is_archived WHERE id = ?")->execute([$id]);
    }
    echo json_encode(['success' => true]);
    exit;
}

if ($action === 'bulk_action') {
    $ids = $_POST['ids'] ?? [];
    $bulkCmd = $_POST['command'] ?? '';
    
    if (is_array($ids) && !empty($ids)) {
        $numericIds = array_filter($ids, fn($i) => !str_starts_with($i, 'req_'));
        if (!empty($numericIds)) {
            $inClause = implode(',', array_map('intval', $numericIds));
            if ($bulkCmd === 'mark_read') {
                $pdo->exec("UPDATE reserva_notifications SET is_read = 1 WHERE id IN ($inClause)");
            } elseif ($bulkCmd === 'archive') {
                $pdo->exec("UPDATE reserva_notifications SET is_archived = 1 WHERE id IN ($inClause)");
            } elseif ($bulkCmd === 'pin') {
                $pdo->exec("UPDATE reserva_notifications SET is_pinned = 1 WHERE id IN ($inClause)");
            }
        }
    }
    echo json_encode(['success' => true]);
    exit;
}
