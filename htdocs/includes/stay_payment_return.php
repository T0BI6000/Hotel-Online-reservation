<?php
// Shared by both payment return pages, after ownership has been checked.
require_once __DIR__.'/stays.php';
$paymentReturnError='';
$checkoutId=$res['paymongo_session_id']??null;
if (!$checkoutId && (int)($_SESSION['pending_reservation_id']??0)===(int)$resId) $checkoutId=$_SESSION['checkout_id']??null;
if ($checkoutId && preg_match('/^cs_[A-Za-z0-9]+$/',(string)$checkoutId)) {
    try {
        // A later accepted amenity changes the balance, not the original gateway payment.
        // A recorded paid checkout needs no reconciliation merely to view its receipt.
        $paidCheckout=$pdo->prepare("SELECT id FROM reserva_payments WHERE reservation_id=? AND paymongo_ref=? AND status='paid' LIMIT 1");
        $paidCheckout->execute([(int)$resId,(string)$checkoutId]);
        if (!$paidCheckout->fetchColumn()) {
        $expected=!empty($res['is_advance_booking'])?(float)$res['downpayment_amount']:(float)$res['total_amount'];
        $verified=paymongoRetrievePaidCheckout((string)$checkoutId,(int)round($expected*100));
        $settled=staySettlePayment($pdo,(int)$resId,$verified,$expected,(string)$checkoutId);
        $s=$pdo->prepare('SELECT * FROM reserva_reservations WHERE id=?');$s->execute([$resId]);
        $res=array_merge($res,$s->fetch(PDO::FETCH_ASSOC));
        if ($settled['new'] && !$settled['review']) {
            $pdo->prepare("INSERT INTO reserva_notifications(user_id,target_role,reservation_id,message,type) VALUES (?,'user',?,?,'confirmation')")->execute([$res['user_id'],$resId,'Your payment was verified and your reservation is confirmed.']);
            $pdo->prepare("INSERT INTO reserva_notifications(target_role,reservation_id,message,type) VALUES ('admin',?,?,'confirmation')")->execute([$resId,'PayMongo payment received for reservation #'.$resId.'. The reservation is confirmed.']);
        }
        }
    } catch (Throwable $e) { error_log('Payment return: '.$e->getMessage());$paymentReturnError='Waiting for payment confirmation from PayMongo. Check again shortly or contact the front desk. Do not pay again.'; }
}
// Viewing a receipt must never manufacture an offline payment or confirm a pending booking.
