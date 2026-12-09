<?php
require_once '../config/db.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request method.']);
    exit;
}

$code = isset($_POST['code']) ? strtoupper(trim($_POST['code'])) : '';
$subtotal = isset($_POST['subtotal']) ? floatval($_POST['subtotal']) : 0;

if (empty($code) || $subtotal <= 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid data provided.']);
    exit;
}

try {
    $stmt = $pdo->prepare("SELECT * FROM reserva_promotions WHERE code = ? AND status = 'active'");
    $stmt->execute([$code]);
    $promo = $stmt->fetch();

    if (!$promo) {
        echo json_encode(['success' => false, 'message' => 'Invalid or expired promo code.']);
        exit;
    }

    // Check dates
    $today = date('Y-m-d');
    if ($promo['start_date'] && $today < $promo['start_date']) {
        echo json_encode(['success' => false, 'message' => 'This promo code is not active yet.']);
        exit;
    }
    if ($promo['end_date'] && $today > $promo['end_date']) {
        echo json_encode(['success' => false, 'message' => 'This promo code has expired.']);
        exit;
    }

    // Check usage limits
    if ($promo['usage_limit'] && $promo['used_count'] >= $promo['usage_limit']) {
        echo json_encode(['success' => false, 'message' => 'This promo code has reached its usage limit.']);
        exit;
    }

    echo json_encode([
        'success' => true,
        'promo_id' => $promo['id'],
        'code' => $promo['code'],
        'discount_type' => $promo['discount_type'],
        'discount_value' => floatval($promo['discount_value']),
        'message' => 'Promo code applied successfully!'
    ]);
} catch (PDOException $e) {
    echo json_encode(['success' => false, 'message' => 'An error occurred while validating the code.']);
}
?>
