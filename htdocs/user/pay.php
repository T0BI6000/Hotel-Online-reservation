<?php
require_once '../config/db.php';
require_once '../includes/auth.php';
require_once '../includes/stays.php';
require_once '../includes/paymongo_checkout.php';
requireLogin();
$error = '';
try {
    $id = filter_var($_GET['id'] ?? '', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) ?: 0;
    $s = $pdo->prepare('SELECT * FROM reserva_reservations WHERE id=? AND user_id=?');
    $s->execute([$id, $_SESSION['user_id']]);
    $reservation = $s->fetch(PDO::FETCH_ASSOC);
    if (!$reservation) { http_response_code(404); throw new RuntimeException('Booking not found.'); }
    if (!empty($reservation['needs_review'])) throw new RuntimeException('Payment received. Contact the hotel about this booking; do not pay again.');
    if (!in_array($reservation['status'], ['pending','confirmed','checked_in','completed'], true)) throw new RuntimeException('This booking cannot be paid online. Contact the hotel.');
    $s = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM reserva_payments WHERE reservation_id=? AND status='paid'");
    $s->execute([$id]);
    $paid = (float)$s->fetchColumn();
    if ($paid >= (float)$reservation['total_amount']) { header('Location: invoice.php?id='.$id); exit; }
    if ($paid > 0 || $reservation['status'] !== 'pending') throw new RuntimeException('Please contact the hotel to settle the remaining balance. Your existing payment is recorded; do not pay the original checkout again.');
    $checkoutId = (string)($reservation['paymongo_session_id'] ?? '');
    if (!$checkoutId) throw new RuntimeException('There is no active online checkout for this booking. Please contact the hotel to arrange payment.');
    $checkout = paymongoFetchCheckout($checkoutId);
    $url = paymongoCheckoutContinuation($checkout, $checkoutId);
    if ($url === null) { header('Location: payment_success.php?id='.$id); exit; }
    $pdo->beginTransaction();
    stayLockRoom($pdo, (int)$reservation['room_id']);
    $s = $pdo->prepare('SELECT * FROM reserva_reservations WHERE id=? AND user_id=? FOR UPDATE');
    $s->execute([$id, $_SESSION['user_id']]);
    $fresh = $s->fetch(PDO::FETCH_ASSOC);
    if (!$fresh || $fresh['status'] !== 'pending' || !empty($fresh['needs_review']) || $fresh['paymongo_session_id'] !== $checkoutId) throw new RuntimeException('This booking has changed. Please open its latest details before paying.');
    $s = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM reserva_payments WHERE reservation_id=? AND status='paid'");$s->execute([$id]);
    if ((float)$s->fetchColumn() > 0) throw new RuntimeException('A payment is already recorded. Please check your booking; do not pay again.');
    if (stayBounds($fresh)[1] <= stayNow()) throw new RuntimeException('The reserved stay has ended. Contact the hotel before paying.');
    stayAssertAvailable($pdo, (int)$fresh['room_id'], $fresh, $id);
    $pdo->commit();
    header('Location: '.$url);exit;
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $error = $e instanceof PDOException ? 'Payment is temporarily unavailable. Please contact the hotel.' : $e->getMessage();
}
?>
<!doctype html><html lang="en"><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Booking payment</title>
<link rel="stylesheet" href="../assets/css/style.css"><body class="app-page"><main style="max-width:600px;margin:48px auto;padding:24px"><h1>Booking payment</h1><p role="status"><?= htmlspecialchars($error) ?></p><p><a href="dashboard.php#my-bookings">Back to My Bookings</a></p><p><a href="../index.php#contact">Contact Hotel</a></p></main></body></html>
