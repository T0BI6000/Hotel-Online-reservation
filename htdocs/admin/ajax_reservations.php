<?php
require_once '../includes/stays.php';
require_once '../includes/amenities.php';
require_once '../config/db.php';
require_once '../includes/auth.php';
requireLogin(); requireAdmin();
require_once __DIR__.'/../includes/admin_operations.php';
$activeBookingSql=adminActiveBookingSql();
require_once '../includes/discount_verification.php';

header('Content-Type: application/json');

$today = date('Y-m-d');
$quick_filter = trim($_GET['quick_filter'] ?? 'all');
$status = trim($_GET['status'] ?? '');
$search = trim($_GET['search'] ?? '');
$payment_status = trim($_GET['payment_status'] ?? '');
$booking_source = trim($_GET['booking_source'] ?? '');
$room_type = trim($_GET['room_type'] ?? '');
$date = trim($_GET['date'] ?? '');

$page   = max(1, intval($_GET['page'] ?? 1));
$limit  = 10;
$offset = ($page - 1) * $limit;

$whereClauses = [];
$params = [];

// 1. Quick Filters
if ($quick_filter === 'arriving_today') {
    $whereClauses[] = "r.check_in=? AND r.status IN ('confirmed','pending') AND $activeBookingSql";
    $params[] = $today;
} elseif ($quick_filter === 'departures_today') {
    $whereClauses[] = "r.check_out = ? AND r.status = 'checked_in'";
    $params[] = $today;
} elseif ($quick_filter === 'checked_in') {
    $whereClauses[] = "r.status = 'checked_in'";
} elseif ($quick_filter === 'upcoming') {
    $whereClauses[] = "r.check_in>? AND r.status IN ('confirmed','pending') AND $activeBookingSql";
    $params[] = $today;
} elseif ($quick_filter === 'needs_payment') {
    $whereClauses[] = "$activeBookingSql AND (
        r.payment_status != 'paid' OR 
        (SELECT COALESCE(SUM(amount), 0) FROM reserva_payments WHERE reservation_id = r.id AND status = 'paid') < r.total_amount
    )";
} elseif ($quick_filter === 'completed') {
    $whereClauses[] = "r.status IN ('completed', 'checked_out')";
} elseif ($quick_filter === 'cancelled') {
    $whereClauses[] = "r.status IN ('cancelled', 'refunded')";
}

// 2. Advanced Filters
if ($status) {
    $whereClauses[] = "r.status = ?";
    $params[] = $status;
}
if ($payment_status) {
    if ($payment_status === 'paid') {
        $whereClauses[] = "((SELECT COALESCE(SUM(amount), 0) FROM reserva_payments WHERE reservation_id = r.id AND status = 'paid') >= r.total_amount AND r.total_amount > 0)";
    } elseif ($payment_status === 'partial') {
        $whereClauses[] = "((SELECT COALESCE(SUM(amount), 0) FROM reserva_payments WHERE reservation_id = r.id AND status = 'paid') > 0 AND (SELECT COALESCE(SUM(amount), 0) FROM reserva_payments WHERE reservation_id = r.id AND status = 'paid') < r.total_amount)";
    } elseif ($payment_status === 'pending') {
        $whereClauses[] = "((SELECT COALESCE(SUM(amount), 0) FROM reserva_payments WHERE reservation_id = r.id AND status = 'paid') = 0 AND r.payment_status != 'refunded')";
    } elseif ($payment_status === 'refunded') {
        $whereClauses[] = "r.payment_status = 'refunded'";
    } else {
        $whereClauses[] = "r.payment_status = ?";
        $params[] = $payment_status;
    }
}
if ($booking_source) {
    $whereClauses[] = "r.booking_type = ?";
    $params[] = $booking_source;
}
if ($room_type) {
    $whereClauses[] = "rm.room_type = ?";
    $params[] = $room_type;
}
if ($date) {
    $whereClauses[] = "(DATE(r.check_in) = ? OR DATE(r.check_out) = ?)";
    $params[] = $date;
    $params[] = $date;
}
if ($search) {
    $whereClauses[] = "(u.name LIKE ? OR u.email LIKE ? OR r.id = ? OR rm.room_number LIKE ?)";
    $searchWildcard = "%$search%";
    $params[] = $searchWildcard;
    $params[] = $searchWildcard;
    $params[] = preg_match('/^(?:#?RES-)?0*(\d+)$/i',$search,$searchMatch) ? (int)$searchMatch[1] : 0;
    $params[] = $searchWildcard;
}

$where = $whereClauses ? "WHERE " . implode(" AND ", $whereClauses) : "";

// Total Count
$countStmt = $pdo->prepare("
    SELECT COUNT(*) 
    FROM reserva_reservations r
    JOIN reserva_users u ON r.user_id = u.id
    JOIN reserva_rooms rm ON r.room_id = rm.id
    $where
");
$countStmt->execute($params);
$totalRows = $countStmt->fetchColumn();
$totalPages = ceil($totalRows / $limit);

// Paginated Results
$stmt = $pdo->prepare("
    SELECT r.*, u.name as guest, u.email, u.phone, rm.room_number, rm.room_type, rm.price_per_night,
    DATEDIFF(r.check_out, r.check_in) as nights
    FROM reserva_reservations r
    JOIN reserva_users u ON r.user_id = u.id
    JOIN reserva_rooms rm ON r.room_id = rm.id
    $where 
    ORDER BY 
        CASE 
            WHEN r.check_in = '$today' AND r.status IN ('confirmed', 'pending') THEN 1
            WHEN r.check_out = '$today' AND r.status = 'checked_in' THEN 2
            WHEN r.status = 'checked_in' THEN 3
            WHEN r.status = 'confirmed' THEN 4
            WHEN r.status = 'pending' THEN 5
            ELSE 6
        END,
        r.check_in ASC, r.created_at DESC
    LIMIT $limit OFFSET $offset
");
$stmt->execute($params);
$reservations = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Attach details and front-desk operational intelligence
foreach ($reservations as &$res) {
    $claim=discountClaim($pdo,(int)$res['id']);
    $res['discount_verification'] = $claim;
    $res['stay_label']=stayLabel($res);
    $res['arrival_display']=stayDate($res);
    $res['departure_display']=stayDate($res,true);
    // Fetch payments
    $payStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) as total_paid, MAX(payment_method) as method, MAX(payment_date) as last_payment FROM reserva_payments WHERE reservation_id = ? AND status = 'paid'");
    $payStmt->execute([$res['id']]);
    $payData = $payStmt->fetch(PDO::FETCH_ASSOC);
    $amountPaid = floatval($payData['total_paid'] ?? 0);
    $totalAmount = floatval($res['total_amount'] ?? 0);
    $balance = max(0, $totalAmount - $amountPaid);

    $res['amount_paid'] = $amountPaid;
    $res['payment_method'] = $payData['method'] ?: ($amountPaid > 0 ? 'Paid Online' : 'Pay at Front Desk');
    $res['last_payment_date'] = $payData['last_payment'];
    $res['balance'] = $balance;

    // Financial Progression
    $paidPct = $totalAmount > 0 ? min(100, round(($amountPaid / $totalAmount) * 100)) : 0;
    $res['paid_pct'] = $paidPct;

    if ($res['payment_status'] === 'refunded' || $res['status'] === 'refunded') {
        $res['computed_payment_status'] = 'refunded';
        $res['payment_badge_label'] = 'Refunded';
    } elseif ($totalAmount > 0 && $amountPaid >= $totalAmount) {
        $res['computed_payment_status'] = 'paid';
        $res['payment_badge_label'] = 'Fully Paid';
    } elseif ($amountPaid > 0) {
        $res['computed_payment_status'] = 'partial';
        $res['payment_badge_label'] = "$paidPct% Paid";
    } else {
        $res['computed_payment_status'] = 'unpaid';
        $res['payment_badge_label'] = 'Unpaid';
    }

    // Operational Dates & Urgency
    $cIn = $res['check_in'];
    $cOut = $res['check_out'];
    $resStatus = $res['status'];

    $isArrivingToday = ($cIn === $today && in_array($resStatus, ['confirmed', 'pending']));
    $isDepartingToday = ($cOut === $today && $resStatus === 'checked_in');
    $isOverdueCheckout = (stayBounds($res)[1] < stayNow() && $resStatus === 'checked_in');
    $isOverdueCheckin = ($cIn < $today && in_array($resStatus, ['confirmed', 'pending']));

    $res['is_arriving_today'] = $isArrivingToday;
    $res['is_departing_today'] = $isDepartingToday;
    $res['is_today'] = ($isArrivingToday || $isDepartingToday);

    // Front-Desk Stay / Check-in-out Status
    if (!empty($res['needs_review'])) {
        $res['stay_status_label']='Needs room review';$res['stay_status_badge']='overdue';
    } elseif ($resStatus === 'checked_in') {
        if ($isOverdueCheckout) {
            $res['stay_status_label']='Checkout overdue';$res['stay_status_badge']='overdue';
        } elseif ($isDepartingToday) {
            $res['stay_status_label'] = 'Departing Today';
            $res['stay_status_badge'] = 'today-depart';
        } elseif ($isOverdueCheckout) {
            $overDays = (int)((strtotime($today) - strtotime($cOut)) / 86400);
            $res['stay_status_label'] = "Checkout Overdue · {$overDays}d";
            $res['stay_status_badge'] = 'overdue';
        } else {
            $res['stay_status_label'] = 'Currently In-House';
            $res['stay_status_badge'] = 'in-house';
        }
    } elseif (in_array($resStatus, ['confirmed', 'pending'])) {
        if ($isArrivingToday) {
            $res['stay_status_label'] = 'Arriving Today';
            $res['stay_status_badge'] = 'today-arrive';
        } elseif ($isOverdueCheckin) {
            $overDays = (int)((strtotime($today) - strtotime($cIn)) / 86400);
            $res['stay_status_label'] = "Check-in Overdue · {$overDays}d";
            $res['stay_status_badge'] = 'overdue';
        } else {
            $daysUntil = (int)((strtotime($cIn) - strtotime($today)) / 86400);
            $res['stay_status_label'] = "In $daysUntil day" . ($daysUntil > 1 ? 's' : '');
            $res['stay_status_badge'] = 'upcoming';
        }
    } elseif (in_array($resStatus, ['completed', 'checked_out'])) {
        $res['stay_status_label'] = 'Completed ' . date('M d', strtotime($cOut));
        $res['stay_status_badge'] = 'completed';
    } elseif (in_array($resStatus, ['cancelled', 'refunded'])) {
        $res['stay_status_label'] = ucfirst($resStatus);
        $res['stay_status_badge'] = 'cancelled';
    } else {
        $res['stay_status_label'] = ucfirst($resStatus);
        $res['stay_status_badge'] = 'neutral';
    }

    $res['actionable']=adminBookingEligible(array_replace($res,['total_paid'=>$amountPaid]),stayNow());
    if(in_array($resStatus,['pending','confirmed'],true)&&!$res['actionable']){
        $res['stay_status_label']=!empty($res['needs_review'])?'Needs room review':($resStatus==='pending'?'Hold expired · review booking':'Stay dates passed · review booking');
        $res['stay_status_badge']='overdue';
    }
    // Payment Attention Flag: only if unpaid/partial AND active or arriving/departing
    $res['payment_attention'] = ($balance>0 && $res['actionable'] && in_array($resStatus,['checked_in','confirmed','pending']));

    // Fetch Add-ons
    $addonStmt = $pdo->prepare("SELECT a.name, ra.quantity, ra.subtotal FROM reserva_reservation_addons ra JOIN reserva_addons a ON ra.addon_id = a.id WHERE ra.reservation_id = ?");
    $addonStmt->execute([$res['id']]);
    $res['addons'] = array_merge($addonStmt->fetchAll(PDO::FETCH_ASSOC),amenityBilledRows($pdo,(int)$res['id']));
    $res['addons_total'] = array_sum(array_column($res['addons'], 'subtotal'));
    $amenityRequests=amenityRows($pdo,(int)$res['id']);
    $res['amenity_checkout_blocked']=false;
    foreach($amenityRequests as $extra) {
        if(in_array($extra['status'],['requested','accepted'],true) || ($extra['status']==='delivered' && (float)$res['total_amount']>$amountPaid+0.001)) $res['amenity_checkout_blocked']=true;
    }
    
    // Auto-calculate room rate
    $res['room_rate_total'] = stayRoomTotal($res);
    if ($claim) {
        $res['room_rate_total'] = (float)$claim['room_subtotal'];
        $res['price_per_night'] = $res['room_rate_total'] / max(1, $res['nights']);
    }
    
    // Timeline Data
    $res['timeline'] = [
        ['title' => 'Booking Created', 'time' => $res['created_at'], 'status' => 'past']
    ];
    
    if ($res['amount_paid'] > 0) {
        $res['timeline'][] = ['title' => 'Payment Received', 'time' => $res['last_payment_date'], 'status' => 'past'];
    }
    if ($res['checked_in_at']) {
        $res['timeline'][] = ['title' => 'Checked In', 'time' => $res['checked_in_at'], 'status' => 'past'];
    }
    if ($res['checked_out_at']) {
        $res['timeline'][] = ['title' => 'Checked Out', 'time' => $res['checked_out_at'], 'status' => 'past'];
    }
    if ($res['status'] === 'completed' && !$res['checked_out_at']) {
        $res['timeline'][] = ['title' => 'Completed', 'time' => $res['updated_at'] ?? '', 'status' => 'past'];
    }
    if ($res['status'] === 'cancelled') {
        $res['timeline'][] = ['title' => 'Cancelled', 'time' => $res['cancelled_at'] ?? $res['updated_at'], 'status' => 'danger'];
    }
    
    // Tags / Chips
    $tags = [];
    if (($res['stay_type']??'overnight')==='short') $tags[]=['label'=>$res['stay_label'],'type'=>'purple'];
    if (!empty($res['needs_review'])) $tags[]=['label'=>'Staff review','type'=>'orange'];
    if ($res['booking_type'] === 'online') $tags[] = ['label' => 'Online', 'type' => 'blue'];
    if ($res['booking_type'] === 'walkin') $tags[] = ['label' => 'Walk-in', 'type' => 'purple'];
    if ($res['booking_type'] === 'admin') $tags[] = ['label' => 'Front Desk', 'type' => 'gray'];
    if ($claim) $tags[] = ['label' => strtoupper($claim['discount_type']) . ' 20%', 'type' => 'orange'];
    elseif ($res['discount_type'] === 'senior') $tags[] = ['label' => 'Senior 20%', 'type' => 'orange'];
    elseif ($res['discount_type'] === 'pwd') $tags[] = ['label' => 'PWD 20%', 'type' => 'orange'];
    $res['tags'] = $tags;
}

// Calculate Live Operational Metrics & Quick Counts
$cntAll = (int)$pdo->query("SELECT COUNT(*) FROM reserva_reservations")->fetchColumn();
$cntArrivingToday = (int)$pdo->query("SELECT COUNT(*) FROM reserva_reservations r WHERE r.check_in='$today' AND r.status IN ('confirmed','pending') AND $activeBookingSql")->fetchColumn();
$cntDepartingToday = (int)$pdo->query("SELECT COUNT(*) FROM reserva_reservations WHERE check_out = '$today' AND status = 'checked_in'")->fetchColumn();
$cntCheckedIn = (int)$pdo->query("SELECT COUNT(DISTINCT room_id) FROM reserva_reservations WHERE status='checked_in'")->fetchColumn();
$cntUpcoming = (int)$pdo->query("SELECT COUNT(*) FROM reserva_reservations r WHERE r.check_in>'$today' AND r.status IN ('confirmed','pending') AND $activeBookingSql")->fetchColumn();
$cntNeedsPayment = (int)$pdo->query("
    SELECT COUNT(*) FROM reserva_reservations r 
    WHERE $activeBookingSql AND (
        r.payment_status != 'paid' OR 
        (SELECT COALESCE(SUM(amount), 0) FROM reserva_payments WHERE reservation_id = r.id AND status = 'paid') < r.total_amount
    )
")->fetchColumn();
$cntCompleted = (int)$pdo->query("SELECT COUNT(*) FROM reserva_reservations WHERE status IN ('completed', 'checked_out')")->fetchColumn();
$cntCancelled = (int)$pdo->query("SELECT COUNT(*) FROM reserva_reservations WHERE status IN ('cancelled', 'refunded')")->fetchColumn();

echo json_encode([
    'success' => true,
    'data' => $reservations,
    'total' => $totalRows,
    'page' => $page,
    'totalPages' => $totalPages,
    'quick_counts' => [
        'all' => $cntAll,
        'arriving_today' => $cntArrivingToday,
        'departures_today' => $cntDepartingToday,
        'checked_in' => $cntCheckedIn,
        'upcoming' => $cntUpcoming,
        'needs_payment' => $cntNeedsPayment,
        'completed' => $cntCompleted,
        'cancelled' => $cntCancelled
    ]
]);
