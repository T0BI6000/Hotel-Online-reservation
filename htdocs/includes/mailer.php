<?php
require_once __DIR__.'/stays.php';
require_once __DIR__.'/amenities.php';
function sendEmail($to, $toName, $subject, $body, $attachments = []) {
    // On localhost, log emails to file instead of sending
    if (MAIL_TEST_MODE) {
        $logDir = __DIR__ . '/../logs';
        if (!is_dir($logDir)) mkdir($logDir, 0755, true);
        $log = "[" . date('Y-m-d H:i:s') . "]\n";
        $log .= "TO: $toName <$to>\n";
        $log .= "SUBJECT: $subject\n";
        if (!empty($attachments)) {
            $log .= "ATTACHMENTS: " . implode(', ', array_column($attachments, 'name')) . "\n";
        }
        // Never write live password-reset tokens to disk.
        $log .= "BODY:\n" . preg_replace('/([?&]token=)[A-Za-z0-9]+/', '$1[redacted]', strip_tags($body)) . "\n";
        $log .= str_repeat('-', 60) . "\n";
        file_put_contents("$logDir/mail.log", $log, FILE_APPEND);
        return true;
    }

    // Live mode: use PHPMailer
    if (!file_exists(__DIR__ . '/../vendor/autoload.php')) return false;
    require_once __DIR__ . '/../vendor/autoload.php';
    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = MAIL_HOST;
        $mail->SMTPAuth   = true;
        $mail->Username   = MAIL_USERNAME;
        $mail->Password   = MAIL_PASSWORD;
        $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = MAIL_PORT;
        $mail->CharSet    = 'UTF-8';
        $mail->Timeout    = 20;
        $mail->SMTPOptions = [
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true
            ]
        ];
        // MAIL_FROM_ADDRESS is optional; SMTP services like Mailtrap use a login that isn't an email address.
        $mail->setFrom(defined('MAIL_FROM_ADDRESS') ? MAIL_FROM_ADDRESS : MAIL_USERNAME, MAIL_FROM_NAME);
        $mail->addAddress($to, $toName);
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $body;

        // Attach files (e.g. Official Receipt PNG)
        if (!empty($attachments)) {
            foreach ($attachments as $att) {
                if (!empty($att['string']) && !empty($att['name'])) {
                    $mail->addStringAttachment($att['string'], $att['name'], 'base64', $att['type'] ?? 'image/png');
                } elseif (!empty($att['path']) && !empty($att['name'])) {
                    $mail->addAttachment($att['path'], $att['name']);
                }
            }
        }

        $mail->send();
        return true;
    } catch (\Exception $e) {
        $logDir = __DIR__ . '/../logs';
        if (!is_dir($logDir)) @mkdir($logDir, 0755, true);
        @file_put_contents("$logDir/mail_error.log", "[" . date('Y-m-d H:i:s') . "] Failed to send to $to ($toName): " . $mail->ErrorInfo . " | " . $e->getMessage() . "\n", FILE_APPEND);
        error_log("Email failed to $to: " . $mail->ErrorInfo);
        return false;
    }
}

function sendBookingConfirmation($pdo, $reservationId) {
    require_once __DIR__ . '/discount_verification.php';
    $discountNotice = htmlspecialchars(discountNotice(discountClaim($pdo, (int)$reservationId)), ENT_QUOTES, 'UTF-8');
    $stmt = $pdo->prepare("
        SELECT r.*, u.name, u.email, rm.room_number, rm.room_type, rm.price_per_night,
               (SELECT payment_method FROM reserva_payments WHERE reservation_id = r.id AND status='paid' ORDER BY payment_date DESC LIMIT 1) as payment_method
        FROM reserva_reservations r
        JOIN reserva_users u ON r.user_id = u.id
        JOIN reserva_rooms rm ON r.room_id = rm.id
        WHERE r.id = ?
    ");
    $stmt->execute([$reservationId]);
    $res = $stmt->fetch();
    if (!$res || !empty($res['needs_review']) || !in_array($res['status'],['confirmed','checked_in','completed'],true)) return false;

    $nights = (new DateTime($res['check_out']))->diff(new DateTime($res['check_in']))->days;
    $refId = RES_PREFIX . str_pad($reservationId, 6, '0', STR_PAD_LEFT);
    $subject = HOTEL_NAME . " - Official Payment Receipt & Booking Confirmation [" . $refId . "]";
    
    // Split name to first name
    $firstName = explode(' ', trim($res['name']))[0];
    
    $qrUrl = "https://chart.googleapis.com/chart?chs=150x150&cht=qr&chl=" . urlencode($refId);
    
    // Calculations
    $paid = ($res['downpayment_status'] == 'paid') ? $res['downpayment_amount'] : $res['total_amount'];
    if ($res['status'] == 'confirmed' && $res['is_advance_booking'] == 0 && $res['downpayment_status'] == 'not_required') {
        // Fully paid or not paid yet? Depends on logic. Usually total_amount if not advance.
        // Actually, if downpayment_status is paid, paid = downpayment. Else if total_amount is paid online, paid = total_amount.
        $paid = $res['total_amount']; 
    }
    // Check reserva_payments just to be perfectly sure of paid amount
    $paidStmt = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM reserva_payments WHERE reservation_id = ? AND status='paid'");
    $paidStmt->execute([$reservationId]);
    $actualPaid = $paidStmt->fetchColumn();
    $paid = $actualPaid > 0 ? $actualPaid : 0;
    
    $balance = max(0, $res['total_amount'] - $paid);
    
    // Add-ons retrieval
    $addonRowsHtml = '';
    $addonsMailStmt = $pdo->prepare("SELECT ra.quantity, ra.subtotal, a.name FROM reserva_reservation_addons ra JOIN reserva_addons a ON ra.addon_id = a.id WHERE ra.reservation_id = ?");
    $addonsMailStmt->execute([$reservationId]);
    $mailAddons = array_merge($addonsMailStmt->fetchAll(),amenityBilledRows($pdo,(int)$reservationId));
    $mailAddonsTotal = 0;
    if (!empty($mailAddons)) {
        foreach ($mailAddons as $ma) {
            $mailAddonsTotal += floatval($ma['subtotal']);
            $addonRowsHtml .= "
              <tr>
                <td style='padding:6px 0; color:#64748B;'>• " . htmlspecialchars($ma['name']) . " × " . $ma['quantity'] . "</td>
                <td style='padding:6px 0; color:#0F172A; text-align:right;'>" . CURRENCY_SYM . number_format($ma['subtotal'], 2) . "</td>
              </tr>";
        }
    }

    $roomBaseTotal = stayRoomTotal($res);
    $stayText=htmlspecialchars(stayLabel($res));
    $discAmt = floatval($res['discount_amount'] ?? 0);
    $netSubtotal = ($roomBaseTotal - $discAmt) + $mailAddonsTotal;
    $tax = $res['total_amount'] - $netSubtotal;
    if ($tax < 0) $tax = 0;

    $guests = $res['adults'] . ' Adult' . ($res['adults']>1?'s':'');
    if ($res['children'] > 0) {
        $guests .= ', ' . $res['children'] . ' Child' . ($res['children']>1?'ren':'');
    }
    
    $paymentMethod = $res['payment_method'] ? htmlspecialchars($res['payment_method']) : 'Credit/Debit Card';

    $tokenSecret = defined('PAYMONGO_SECRET_KEY') ? PAYMONGO_SECRET_KEY : 'reserva_secret';
    $receiptToken = substr(hash('sha256', $reservationId . ($res['created_at'] ?? '') . $tokenSecret), 0, 32);
    $receiptPngUrl = SITE_URL . "/user/invoice.php?id=" . $reservationId . "&receipt=1&download_png=1&token=" . $receiptToken;
    $receiptViewUrl = SITE_URL . "/user/invoice.php?id=" . $reservationId . "&receipt=1&token=" . $receiptToken;

    $body = "
    <div style='background-color:#F8FAFC; padding:40px 20px; font-family:\"Inter\", \"Helvetica Neue\", Helvetica, Arial, sans-serif; color:#334155;'>
      <div style='max-width:600px; margin:0 auto; background:#FFFFFF; border-radius:16px; overflow:hidden; box-shadow:0 10px 25px rgba(0,0,0,0.05);'>
        
        <!-- Header & Success Badge -->
        <div style='background:linear-gradient(135deg, #0B192C 0%, #1a365d 100%); padding:40px 30px; text-align:center;'>
          <h1 style='color:#FFFFFF; margin:0 0 16px 0; font-size:28px; letter-spacing:2px; text-transform:uppercase;'>" . htmlspecialchars(HOTEL_NAME) . "</h1>
          
          <div style='display:inline-block; background-color:rgba(34, 197, 94, 0.15); border:1px solid rgba(34, 197, 94, 0.3); padding:8px 16px; border-radius:30px; color:#4ADE80; font-size:14px; font-weight:600; letter-spacing:0.5px;'>
             ✓ Reservation Confirmed & Paid
          </div>
          <p style='color:#94A3B8; margin:12px 0 0; font-size:14px; letter-spacing:1px;'>Reference {$refId}</p>
        </div>

        <!-- Hero & Greeting -->
        <div style='padding:30px 30px 16px 30px;'>
          <h2 style='color:#0F172A; margin:0 0 16px 0; font-size:24px;'>🎉 Your Booking is Confirmed!</h2>
          <p style='font-size:16px; line-height:1.6; margin:0 0 12px 0;'>Hello <strong style='color:#0F172A;'>{$res['name']}</strong>,</p>
          <p style='font-size:15px; line-height:1.6; margin:0; color:#475569;'>Thank you for choosing " . htmlspecialchars(HOTEL_NAME) . ". Your payment has been received and verified. Your official receipt is ready below for instant download.</p>
        </div>

        <!-- High-Priority Receipt Download Card -->
        <div style='padding:0 30px 24px 30px;'>
          <div style='background:linear-gradient(135deg, #FFFDF5 0%, #FEF3C7 100%); border:2px solid #F59E0B; border-radius:14px; padding:24px 20px; text-align:center;'>
            <div style='font-size:12px; font-weight:800; color:#B45309; text-transform:uppercase; letter-spacing:1.5px; margin-bottom:8px;'>
              🧾 OFFICIAL RECEIPT READY
            </div>
            <h3 style='margin:0 0 10px 0; color:#78350F; font-size:20px; font-weight:800;'>Download Your Payment Receipt</h3>
            <p style='margin:0 0 18px 0; font-size:14px; color:#92400E; line-height:1.5;'>
              Tap the button below to immediately download your high-resolution official receipt image (PNG) directly to your phone or computer.
            </p>
            <div>
              <a href='{$receiptPngUrl}' style='display:inline-block; background:linear-gradient(135deg, #D97706 0%, #B45309 100%); color:#FFFFFF; text-decoration:none; padding:15px 32px; border-radius:10px; font-weight:800; font-size:16px; letter-spacing:0.5px; box-shadow:0 6px 18px rgba(180,83,9,0.35); margin:6px 4px;'>
                📸 DOWNLOAD RECEIPT (PNG)
              </a>
              <a href='{$receiptViewUrl}' style='display:inline-block; background:#1E1B2E; color:#FFFFFF; text-decoration:none; padding:15px 22px; border-radius:10px; font-weight:700; font-size:14px; margin:6px 4px;'>
                🧾 View Receipt
              </a>
            </div>
            <p style='margin:12px 0 0 0; font-size:12px; color:#A16207;'>✓ Direct 1-tap download &bull; No login required</p>
          </div>
        </div>

        <p style='padding:0 30px;line-height:1.6;'>{$discountNotice}</p>
        <!-- Reservation Details Grid -->
        <div style='padding:0 30px;'>
          <div style='background:#F8FAFC; border:1px solid #E2E8F0; border-radius:12px; padding:24px; margin-bottom:24px;'>
            <h3 style='margin:0 0 16px 0; font-size:16px; color:#0F172A; text-transform:uppercase; letter-spacing:1px; border-bottom:1px solid #E2E8F0; padding-bottom:12px;'>Reservation Details</h3>
            
            <table style='width:100%; border-collapse:collapse; font-size:15px;'>
              <tr>
                <td style='padding:12px 0; color:#64748B; width:40%;'>🛏 Room</td>
                <td style='padding:12px 0; color:#0F172A; font-weight:600; text-align:right;'>{$res['room_type']} ({$res['room_number']})</td>
              </tr>
              <tr>
                <td style='padding:12px 0; color:#64748B;'>👥 Guests</td>
                <td style='padding:12px 0; color:#0F172A; font-weight:600; text-align:right;'>{$guests}</td>
              </tr>
              <tr>
                <td style='padding:12px 0; color:#64748B;'>📅 Check-in</td>
                <td style='padding:12px 0; color:#0F172A; font-weight:600; text-align:right;'>" . htmlspecialchars(stayDate($res)) . "</td>
              </tr>
              <tr>
                <td style='padding:12px 0; color:#64748B;'>📅 Check-out</td>
                <td style='padding:12px 0; color:#0F172A; font-weight:600; text-align:right;'>" . htmlspecialchars(stayDate($res,true)) . "</td>
              </tr>
              <tr>
                <td style='padding:12px 0; color:#64748B;'>⏳ Duration</td>
                <td style='padding:12px 0; color:#0F172A; font-weight:600; text-align:right;'>{$stayText}</td>
              </tr>
              <tr>
                <td style='padding:12px 0; color:#64748B;'>✓ Status</td>
                <td style='padding:12px 0; color:#22C55E; font-weight:700; text-align:right;'>Confirmed</td>
              </tr>
            </table>
          </div>
        </div>

        <!-- Payment Summary -->
        <div style='padding:0 30px;'>
          <div style='background:#F8FAFC; border:1px solid #E2E8F0; border-radius:12px; padding:24px; margin-bottom:24px;'>
            <h3 style='margin:0 0 16px 0; font-size:16px; color:#0F172A; text-transform:uppercase; letter-spacing:1px; border-bottom:1px solid #E2E8F0; padding-bottom:12px;'>Payment Summary</h3><p>Complimentary breakfast for 2 included per room.</p>
            
            <table style='width:100%; border-collapse:collapse; font-size:15px;'>
              <tr>
                <td style='padding:8px 0; color:#64748B;'>Room Rate ({$stayText})</td>
                <td style='padding:8px 0; color:#0F172A; text-align:right;'>" . CURRENCY_SYM . number_format($roomBaseTotal, 2) . "</td>
              </tr>" . ($discAmt > 0 ? "
              <tr>
                <td style='padding:8px 0; color:#10B981;'>Discount (" . htmlspecialchars(ucfirst($res['discount_type'] ?? 'Special')) . ")</td>
                <td style='padding:8px 0; color:#10B981; text-align:right;'>-" . CURRENCY_SYM . number_format($discAmt, 2) . "</td>
              </tr>" : "") . (!empty($addonRowsHtml) ? "
              <tr>
                <td colspan='2' style='padding:10px 0 4px 0; color:#0F172A; font-weight:600; font-size:13px; text-transform:uppercase; letter-spacing:0.5px;'>Add-ons Selected</td>
              </tr>" . $addonRowsHtml : "") . "
              <tr>
                <td style='padding:8px 0; color:#64748B;'>Taxes (" . TAX_RATE . "%)</td>
                <td style='padding:8px 0; color:#0F172A; text-align:right;'>" . CURRENCY_SYM . number_format($tax, 2) . "</td>
              </tr>
              <tr>
                <td style='padding:8px 0; color:#0F172A; font-weight:700;'>Total Stay Amount</td>
                <td style='padding:8px 0; color:#0F172A; font-weight:700; text-align:right;'>" . CURRENCY_SYM . number_format($res['total_amount'], 2) . "</td>
              </tr>
              <tr>
                <td style='padding:8px 0; color:#64748B;'>💳 Method</td>
                <td style='padding:8px 0; color:#0F172A; text-align:right;'>{$paymentMethod}</td>
              </tr>
              <tr>
                <td style='padding:12px 0; border-top:1px dashed #CBD5E1; color:#0F172A; font-weight:700;'>Paid Amount</td>
                <td style='padding:12px 0; border-top:1px dashed #CBD5E1; color:#D4AF37; font-weight:700; text-align:right; font-size:18px;'>" . CURRENCY_SYM . number_format($paid, 2) . "</td>
              </tr>
              <tr>
                <td style='padding:8px 0; color:#0F172A; font-weight:700;'>Balance Due</td>
                <td style='padding:8px 0; color:#EF4444; font-weight:700; text-align:right;'>" . CURRENCY_SYM . number_format($balance, 2) . "</td>
              </tr>
            </table>
          </div>
        </div>

        <!-- Hotel Information & QR -->
        <div style='padding:0 30px;'>
          <table style='width:100%; border-collapse:collapse; margin-bottom:24px;'>
            <tr>
              <!-- Hotel Info -->
              <td style='width:100%; vertical-align:top; background:#F8FAFC; border:1px solid #E2E8F0; border-radius:12px; padding:24px;'>
                <h3 style='margin:0 0 16px 0; font-size:16px; color:#0F172A; text-transform:uppercase; letter-spacing:1px; border-bottom:1px solid #E2E8F0; padding-bottom:12px;'>Hotel Information</h3>
                <p style='margin:0 0 8px 0; font-size:14px; color:#475569;'><strong>" . htmlspecialchars(HOTEL_NAME) . "</strong></p>
                <p style='margin:0 0 8px 0; font-size:14px; color:#475569;'>📍 " . htmlspecialchars(HOTEL_ADDRESS) . "</p>
                <p style='margin:0 0 8px 0; font-size:14px; color:#475569;'>📞 " . htmlspecialchars(HOTEL_PHONE) . "</p>
                <p style='margin:0; font-size:14px; color:#475569;'>📧 " . htmlspecialchars(HOTEL_EMAIL) . "</p>
              </td>
            </tr>
          </table>
        </div>

        <!-- What's Next -->
        <div style='padding:0 30px 30px 30px;'>
          <h3 style='margin:0 0 16px 0; font-size:16px; color:#0F172A; text-transform:uppercase; letter-spacing:1px;'>What's Next?</h3>
          <ul style='list-style:none; padding:0; margin:0; font-size:15px; color:#475569; line-height:1.8;'>
             <li><strong style='color:#22C55E; margin-right:8px;'>✔</strong> Reservation confirmed & booked</li>
             <li><strong style='color:#22C55E; margin-right:8px;'>✔</strong> Confirmation email sent successfully</li>
             <li><strong style='color:#D4AF37; margin-right:8px;'>✔</strong> Bring a valid Government ID during check-in</li>
             <li><strong style='color:#D4AF37; margin-right:8px;'>✔</strong> Check-in officially starts at " . date("g:i A", strtotime(CHECKIN_TIME)) . "</li>
          </ul>
        </div>

        <!-- CTA Links -->
        <div style='padding:0 30px 40px 30px; text-align:center;'>
          <a href='{$receiptPngUrl}' style='display:inline-block; background:linear-gradient(135deg, #C8A951 0%, #B38F38 100%); color:#FFFFFF; text-decoration:none; padding:14px 26px; border-radius:8px; font-weight:700; font-size:15px; letter-spacing:0.5px; margin:6px 6px; box-shadow:0 4px 14px rgba(200,169,81,0.35);'>📸 Download Receipt as PNG</a>
          <a href='{$receiptViewUrl}' style='display:inline-block; background-color:#1E1B2E; color:#FFFFFF; text-decoration:none; padding:14px 22px; border-radius:8px; font-weight:600; font-size:14px; letter-spacing:0.5px; margin:6px 6px;'>🧾 View Full Receipt</a>
          <a href='" . SITE_URL . "/user/dashboard.php' style='display:inline-block; background-color:#F1F5F9; color:#0F172A; text-decoration:none; padding:14px 20px; border-radius:8px; border:1px solid #E2E8F0; font-weight:600; font-size:14px; letter-spacing:0.5px; margin:6px 6px;'>My Bookings</a>
          <p style='font-size:13px; color:#64748B; margin:14px 0 0 0;'>Tap <strong>Download Receipt as PNG</strong> to save your high-resolution official receipt image to your phone or PC.</p>
        </div>

        <!-- Footer -->
        <div style='background-color:#F1F5F9; padding:30px; text-align:center; border-top:1px solid #E2E8F0;'>
          <h4 style='margin:0 0 12px 0; font-size:14px; color:#0F172A;'>Need Assistance?</h4>
          <p style='margin:0 0 8px 0; font-size:14px; color:#475569;'>" . htmlspecialchars(HOTEL_EMAIL) . "  &bull;  " . htmlspecialchars(HOTEL_PHONE) . "</p>
          <div style='margin-top:20px; font-size:13px;'>
             <a href='" . SITE_URL . "' style='color:#D4AF37; text-decoration:none; margin:0 12px;'>Visit our website</a>
             <a href='" . SITE_URL . "/privacy.php' style='color:#D4AF37; text-decoration:none; margin:0 12px;'>Privacy Policy</a>
          </div>
          <p style='margin:24px 0 0 0; color:#94A3B8; font-size:12px;'>&copy; " . date('Y') . " " . htmlspecialchars(HOTEL_NAME) . ". All rights reserved.</p>
        </div>

      </div>
    </div>";

    require_once __DIR__ . '/../receipt_generator.php';
    $attachments = [];
    try {
        $pngData = generateReceiptPng($pdo, $reservationId);
        if ($pngData) {
            $attachments[] = [
                'string' => $pngData,
                'name'   => "RESERVA_Receipt_{$refId}.png",
                'type'   => 'image/png'
            ];
        }
    } catch (\Throwable $genEx) {
        error_log("Failed to attach receipt PNG: " . $genEx->getMessage());
    }

    $sent = sendEmail($res['email'], $res['name'], $subject, $body, $attachments);

    if ($sent) {
        try {
            $chkExist = $pdo->prepare("SELECT id FROM reserva_notifications WHERE reservation_id = ? AND category IN ('bookings','payments') AND target_role = 'user' LIMIT 1");
            $chkExist->execute([$reservationId]);
            if (!$chkExist->fetchColumn()) {
                $pdo->prepare("
                    INSERT INTO reserva_notifications 
                    (user_id, target_role, reservation_id, category, title, message, action_url, action_label, priority, sent_at, is_read) 
                    VALUES (?, 'user', ?, 'bookings', 'Booking Confirmed', ?, 'invoice.php?id=$reservationId', 'View Receipt', 'high', NOW(), 0)
                ")->execute([$res['user_id'], $reservationId, "Booking confirmation sent for Reservation " . $refId]);
            }
                
            // Notify Admins
            $chkAdminExist = $pdo->prepare("SELECT id FROM reserva_notifications WHERE reservation_id = ? AND category IN ('bookings','payments') AND target_role = 'admin' LIMIT 1");
            $chkAdminExist->execute([$reservationId]);
            if (!$chkAdminExist->fetchColumn()) {
                $pdo->prepare("
                    INSERT INTO reserva_notifications 
                    (target_role, reservation_id, category, title, message, room_number, guest_name, priority, action_url, action_label, sent_at, is_read) 
                    VALUES ('admin', ?, 'bookings', 'New Booking Received', ?, ?, ?, 'high', 'reservations.php', 'View Reservation', NOW(), 0)
                ")->execute([$reservationId, "New live booking received! Reservation " . $refId, 'RM ' . ($res['room_number'] ?? ''), $res['name'] ?? 'Guest']);
            }
        } catch (\Throwable $notifEx) {
            error_log("Mailer notification error: " . $notifEx->getMessage());
        }
    }
    return $sent;
}

function sendCancellationEmail($pdo, $reservationId) {
    $stmt = $pdo->prepare("SELECT r.*, u.name, u.email, rm.room_number, rm.room_type FROM reserva_reservations r JOIN reserva_users u ON r.user_id = u.id JOIN reserva_rooms rm ON r.room_id = rm.id WHERE r.id = ?");
    $stmt->execute([$reservationId]);
    $res = $stmt->fetch();
    if (!$res) return false;
    
    $refId = RES_PREFIX . str_pad($reservationId, 6, '0', STR_PAD_LEFT);
    $subject = HOTEL_NAME . " - Reservation Cancelled " . $refId;
    $body = "
    <div style='background-color:#F8FAFC; padding:40px 20px; font-family:\"Inter\", \"Helvetica Neue\", Helvetica, Arial, sans-serif; color:#334155;'>
      <div style='max-width:600px; margin:0 auto; background:#FFFFFF; border-radius:16px; overflow:hidden; box-shadow:0 10px 25px rgba(0,0,0,0.05);'>
        
        <!-- Header -->
        <div style='background:linear-gradient(135deg, #1E293B 0%, #0F172A 100%); padding:40px 30px; text-align:center; border-bottom:4px solid #EF4444;'>
          <h1 style='color:#FFFFFF; margin:0; font-size:28px; letter-spacing:2px; text-transform:uppercase;'>" . htmlspecialchars(HOTEL_NAME) . "</h1>
          <p style='color:#94A3B8; margin:8px 0 0; font-size:14px; letter-spacing:1px;'>PREMIUM HOTEL & SUITES</p>
        </div>

        <!-- Body -->
        <div style='padding:40px 30px;'>
          <h2 style='color:#0F172A; margin:0 0 20px 0; font-size:24px;'>Reservation Cancelled</h2>
          <p style='font-size:16px; line-height:1.6; margin:0 0 24px 0;'>Dear <strong style='color:#0F172A;'>{$res['name']}</strong>,</p>
          <p style='font-size:16px; line-height:1.6; margin:0 0 30px 0;'>We are writing to inform you that your reservation <strong>{$refId}</strong> for <strong>Room {$res['room_number']}</strong> has been cancelled.</p>
          
          <div style='background:#FEF2F2; border-left:4px solid #EF4444; padding:20px; margin-bottom:30px; border-radius:4px;'>
            <p style='margin:0; color:#991B1B; font-size:15px; line-height:1.6;'>If you made a downpayment, a refund will be processed to your original payment method within 3-5 business days. We hope to welcome you another time.</p>
          </div>

          <div style='text-align:center;'>
            <a href='" . SITE_URL . "' style='display:inline-block; background-color:#1E293B; color:#FFFFFF; text-decoration:none; padding:14px 32px; border-radius:8px; font-weight:600; font-size:16px; letter-spacing:0.5px;'>Visit Our Website</a>
          </div>
        </div>

        <!-- Footer -->
        <div style='background-color:#F1F5F9; padding:24px 30px; text-align:center; border-top:1px solid #E2E8F0;'>
          <p style='margin:0; color:#94A3B8; font-size:13px;'>&copy; " . date('Y') . " " . htmlspecialchars(HOTEL_NAME) . ". All rights reserved.</p>
        </div>

      </div>
    </div>";
    return sendEmail($res['email'], $res['name'], $subject, $body);
}
?>
