<?php
require_once '../config/db.php';
require_once '../includes/auth.php';
requireLogin();
requireAdmin();

require_once __DIR__.'/../includes/admin_undo.php';
adminUndoWatch($pdo, basename(__FILE__));

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'Invalid method']);
    exit;
}

$action = $_POST['action'] ?? '';

if ($action === 'update_status') {
    $id = intval($_POST['id']);
    $status = $_POST['status'] ?? 'pending';
    
    $completedAt = ($status === 'completed') ? date('Y-m-d H:i:s') : null;
    
    $stmt = $pdo->prepare("UPDATE reserva_guest_requests SET status = ?, completed_at = ? WHERE id = ?");
    $stmt->execute([$status, $completedAt, $id]);
    
    // Notify Guest if completed
    if ($status === 'completed') {
        $req = $pdo->prepare("SELECT reservation_id, user_id, title FROM reserva_guest_requests WHERE id = ?");
        $req->execute([$id]);
        $req = $req->fetch();
        if ($req) {
            $msg = "Your request (" . $req['title'] . ") has been completed by staff.";
            $pdo->prepare("INSERT INTO reserva_notifications (user_id, target_role, reservation_id, message, type) VALUES (?, 'user', ?, ?, 'confirmation')")
                ->execute([$req['user_id'], $req['reservation_id'], $msg]);
        }
    }
    
    echo json_encode(['success' => true]);
    exit;
}

if ($action === 'assign_staff') {
    $id = intval($_POST['id']);
    $staff_id = !empty($_POST['staff_id']) ? intval($_POST['staff_id']) : null;
    
    $stmt = $pdo->prepare("UPDATE reserva_guest_requests SET assigned_to = ? WHERE id = ?");
    $stmt->execute([$staff_id, $id]);
    
    echo json_encode(['success' => true]);
    exit;
}

if ($action === 'add_note') {
    $id = intval($_POST['id']);
    $note = trim($_POST['note'] ?? '');
    
    if (!empty($note)) {
        $stmt = $pdo->prepare("SELECT staff_notes FROM reserva_guest_requests WHERE id = ?");
        $stmt->execute([$id]);
        $existing = $stmt->fetchColumn() ?: '';
        
        $adminStaffName = htmlspecialchars($_SESSION['name'] ?? 'Staff');
        $newNote = "[" . date('M d, g:i A') . " - " . $adminStaffName . "]: " . htmlspecialchars($note);
        $updatedNotes = !empty($existing) ? $existing . "\n" . $newNote : $newNote;
        
        $pdo->prepare("UPDATE reserva_guest_requests SET staff_notes = ? WHERE id = ?")->execute([$updatedNotes, $id]);
    }
    
    echo json_encode(['success' => true]);
    exit;
}

if ($action === 'bulk_action') {
    $bulk_type = $_POST['bulk_type'] ?? '';
    $ids = $_POST['ids'] ?? [];
    
    if (is_array($ids) && !empty($ids)) {
        $cleanIds = array_map('intval', $ids);
        $inQuery = implode(',', array_fill(0, count($cleanIds), '?'));
        
        if ($bulk_type === 'mark_completed') {
            $stmt = $pdo->prepare("UPDATE reserva_guest_requests SET status = 'completed', completed_at = NOW() WHERE id IN ($inQuery)");
            $stmt->execute($cleanIds);
        } elseif ($bulk_type === 'assign') {
            $staff_id = !empty($_POST['staff_id']) ? intval($_POST['staff_id']) : null;
            $params = array_merge([$staff_id], $cleanIds);
            $stmt = $pdo->prepare("UPDATE reserva_guest_requests SET assigned_to = ? WHERE id IN ($inQuery)");
            $stmt->execute($params);
        } elseif ($bulk_type === 'dismiss') {
            $stmt = $pdo->prepare("UPDATE reserva_guest_requests SET status = 'dismissed' WHERE id IN ($inQuery)");
            $stmt->execute($cleanIds);
        }
    }
    
    echo json_encode(['success' => true]);
    exit;
}

echo json_encode(['success' => false, 'error' => 'Unknown action']);
