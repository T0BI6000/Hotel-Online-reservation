<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/mailer.php';

// Find the latest reservation
$stmt = $pdo->query("SELECT id FROM reserva_reservations ORDER BY id DESC LIMIT 1");
$resId = $stmt->fetchColumn();

if ($resId) {
    if (sendBookingConfirmation($pdo, $resId)) {
        echo "Email sent successfully for ID: $resId\n";
    } else {
        echo "Failed to send email.\n";
    }
} else {
    echo "No reservations found to test.\n";
}
?>
