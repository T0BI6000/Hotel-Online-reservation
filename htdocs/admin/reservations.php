<?php
require_once '../config/db.php';
require_once '../includes/auth.php';
require_once '../includes/mailer.php';
requireLogin(); requireAdmin();
require_once __DIR__.'/../includes/admin_operations.php';
$activeBookingSql=adminActiveBookingSql();
require_once '../includes/discount_verification.php';
require_once '../includes/stays.php';
require_once '../includes/amenities.php';

// Handle status update
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $jsonCheckIn = ($_POST['action'] ?? '') === 'checkin'
        && str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
    $checkInResponse = static function (array $result, int $status = 200): void {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($result, JSON_UNESCAPED_UNICODE);
        exit;
    };
    try { discountCheckCsrf($_POST); }
    catch (RuntimeException $e) {
        if ($jsonCheckIn) $checkInResponse(['success'=>false,'message'=>$e->getMessage()], 403);
        http_response_code(403); exit(htmlspecialchars($e->getMessage()));
    }
    $id = intval($_POST['id'] ?? 0);
    $action = $_POST['action'] ?? '';
    if ($action === 'checkin') {
        try {
            discountAdminAction($pdo, (int)$_SESSION['user_id'], $id, $action, $_POST);
            if ($jsonCheckIn) $checkInResponse(['success'=>true,'message'=>'Guest checked in successfully.','reservation_id'=>$id,'status'=>'checked_in']);
            header('Location: reservations.php?msg=updated', true, 303);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Reservation check-in failed [booking '.$id.']: '.$e->getMessage());
            $message = $e instanceof RuntimeException && !($e instanceof PDOException)
                ? $e->getMessage() : 'Check-in could not be saved. Please try again or contact the hotel administrator.';
            if ($jsonCheckIn) $checkInResponse(['success'=>false,'message'=>$message], $e instanceof PDOException || !($e instanceof RuntimeException) ? 500 : 409);
            $_SESSION['reservation_error'] = $message;
            header('Location: reservations.php', true, 303);
        }
        exit;
    }
    
    try {
        $pdo->beginTransaction();
        $lookup=$pdo->prepare('SELECT * FROM reserva_reservations WHERE id=?');$lookup->execute([$id]);$inventoryBooking=$lookup->fetch(PDO::FETCH_ASSOC);
        if (!$inventoryBooking) throw new RuntimeException('Reservation not found.');
        stayLockRoom($pdo,(int)$inventoryBooking['room_id']);
        $lookup=$pdo->prepare('SELECT * FROM reserva_reservations WHERE id=? FOR UPDATE');$lookup->execute([$id]);$inventoryBooking=$lookup->fetch(PDO::FETCH_ASSOC);
        if (in_array($action,['checkout','complete'],true) && $inventoryBooking['status']!=='checked_in') throw new RuntimeException('This guest is no longer checked in. Refresh the reservation.');
        if (in_array($action,['confirm','verify_payment'],true)) {
            if (!in_array($inventoryBooking['status'],['pending','confirmed'],true)) throw new RuntimeException('Only active reservations can be confirmed.');
            if (($inventoryBooking['stay_type']??'overnight')==='short' && stayBounds($inventoryBooking)[1]<=stayNow()) throw new RuntimeException('This short-stay slot has expired. Review it with the guest.');
            stayAssertAvailable($pdo,(int)$inventoryBooking['room_id'],$inventoryBooking,$id);
        }
        $resUser = $pdo->prepare("SELECT user_id FROM reserva_reservations WHERE id = ?");
        $resUser->execute([$id]);
        $u_id = $resUser->fetchColumn();
        
        if ($action === 'confirm' || $action === 'verify_payment') {
            $resStmt = $pdo->prepare("SELECT total_amount, downpayment_amount, is_advance_booking, room_id, status, payment_status FROM reserva_reservations WHERE id = ?");
            $resStmt->execute([$id]);
            $resData = $resStmt->fetch(PDO::FETCH_ASSOC);

            $payCheck = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM reserva_payments WHERE reservation_id = ? AND status = 'paid'");
            $payCheck->execute([$id]);
            $alreadyPaid = (float)$payCheck->fetchColumn();

            $totAmt = (float)($resData['total_amount'] ?? 0);
            $downAmt = (float)($resData['downpayment_amount'] ?? 0);
            $isAdv = !empty($resData['is_advance_booking']);

            if ($alreadyPaid < $totAmt) {
                $methodSelected = trim($_POST['payment_method'] ?? 'Front Desk');
                $refNum = trim($_POST['ref_number'] ?? '');
                if (empty($refNum)) {
                    $refNum = 'TXN-ADM-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
                }
                $amtToRecord = ($isAdv && $downAmt > 0 && $alreadyPaid < $downAmt) ? min($downAmt, $totAmt - $alreadyPaid) : ($totAmt - $alreadyPaid);
                if ($amtToRecord > 0) {
                    $invId = INV_PREFIX . date('Ymd') . '-' . str_pad($id, 4, '0', STR_PAD_LEFT);
                    $pdo->prepare("
                        INSERT INTO reserva_payments (reservation_id, amount, payment_method, status, transaction_id, invoice_id, paymongo_ref, payment_date)
                        VALUES (?, ?, ?, 'paid', ?, ?, ?, NOW())
                    ")->execute([$id, $amtToRecord, $methodSelected, $refNum, $invId, 'ADMIN-' . $refNum]);
                    $alreadyPaid += $amtToRecord;
                }
            }

            $newPayStatus = ($alreadyPaid >= ($totAmt - 0.01)) ? 'paid' : ($alreadyPaid > 0 ? 'partial' : 'pending');

            $pdo->prepare("
                UPDATE reserva_reservations 
                SET status = 'confirmed',
                    payment_status = ?,
                    downpayment_status = CASE WHEN is_advance_booking = 1 THEN 'paid' ELSE 'not_required' END
                WHERE id = ?
            ")->execute([$newPayStatus, $id]);

            if (stayReady($pdo)) $pdo->prepare('UPDATE reserva_reservations SET needs_review=0,hold_expires_at=NULL WHERE id=?')->execute([$id]);

            $pdo->prepare("
                INSERT INTO reserva_notifications 
                (user_id, target_role, reservation_id, category, title, message, action_url, action_label, sent_at, is_read)
                VALUES (?, 'user', ?, 'bookings', 'Reservation Confirmed', ?, 'invoice.php?id=' . ?, 'View Invoice', NOW(), 0)
            ")->execute([$u_id, $id, "Your reservation #$id has been confirmed by hotel administration.", $id]);

            if (file_exists('../vendor/autoload.php')) {
                try {
                    @sendBookingConfirmation($pdo, $id);
                } catch (Throwable $mailEx) {
                    error_log("Confirmation mail error: " . $mailEx->getMessage());
                }
            }
        } elseif ($action === 'checkout' || $action === 'complete') {
            amenityAssertCheckout($pdo,$inventoryBooking);
            $pdo->prepare("UPDATE reserva_reservations SET status = 'completed', checked_out_at = NOW() WHERE id = ?")->execute([$id]);
            $r = $pdo->prepare("SELECT room_id FROM reserva_reservations WHERE id = ?"); $r->execute([$id]); $r = $r->fetch();
            $pdo->prepare("UPDATE reserva_rooms SET status = 'available', housekeeping_status = 'used' WHERE id = ?")->execute([$r['room_id']]);
            $pdo->prepare("
                INSERT INTO reserva_notifications 
                (user_id, target_role, reservation_id, category, title, message, action_url, action_label, sent_at, is_read) 
                VALUES (?, 'user', ?, 'checkouts', 'Checked Out', ?, 'dashboard.php', 'View Dashboard', NOW(), 0)
            ")->execute([$u_id, $id, "You have been checked out for reservation #$id. We hope you enjoyed your stay!"]);
        } elseif ($action === 'cancel') {
            $reason = trim($_POST['cancel_reason'] ?? 'Cancelled by admin');
            $pdo->prepare("UPDATE reserva_reservations SET status = 'cancelled', cancelled_at = NOW(), cancellation_reason = ? WHERE id = ?")->execute([$reason, $id]);
            $r = $pdo->prepare("SELECT room_id FROM reserva_reservations WHERE id = ?"); $r->execute([$id]); $r = $r->fetch();
            $pdo->prepare("UPDATE reserva_rooms SET status = 'available' WHERE id = ?")->execute([$r['room_id']]);
            
            // Restore add-on stock
            $addonsToRestore = $pdo->prepare("SELECT addon_id, quantity FROM reserva_reservation_addons WHERE reservation_id = ?");
            $addonsToRestore->execute([$id]);
            foreach ($addonsToRestore->fetchAll() as $ra) {
                $pdo->prepare("UPDATE reserva_addons SET stock_quantity = stock_quantity + ? WHERE id = ? AND stock_quantity IS NOT NULL AND stock_quantity != -1")
                    ->execute([$ra['quantity'], $ra['addon_id']]);
            }

            if (file_exists('../vendor/autoload.php')) {
                try {
                    @sendCancellationEmail($pdo, $id);
                } catch (Throwable $mailEx) {
                    error_log("Cancel mail error: " . $mailEx->getMessage());
                }
            }
            $pdo->prepare("
                INSERT INTO reserva_notifications 
                (user_id, target_role, reservation_id, category, title, message, action_url, action_label, sent_at, is_read) 
                VALUES (?, 'user', ?, 'checkouts', 'Reservation Cancelled', ?, 'dashboard.php', 'View Bookings', NOW(), 0)
            ")->execute([$u_id, $id, "Your reservation #$id has been cancelled by the administrator. Reason: $reason"]);
        } elseif ($action === 'refund') {
            $pdo->prepare("UPDATE reserva_reservations SET status = 'refunded', payment_status = 'refunded' WHERE id = ?")->execute([$id]);
            $pdo->prepare("
                INSERT INTO reserva_notifications 
                (user_id, target_role, reservation_id, category, title, message, action_url, action_label, sent_at, is_read) 
                VALUES (?, 'user', ?, 'refunds', 'Refund Processed', ?, 'dashboard.php', 'View Details', NOW(), 0)
            ")->execute([$u_id, $id, "Your reservation #$id has been refunded."]);
        }
        $pdo->commit();
        header('Location: reservations.php?msg=updated');
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log("Reservation action error: " . $e->getMessage());
        $_SESSION['reservation_error'] = $e instanceof PDOException ? 'The update could not be saved. Please try again.' : $e->getMessage();
        header('Location: reservations.php');
        exit;
    }
}

// Calculate Front-Desk Operational Metrics
$today = date('Y-m-d');

function getMetric($pdo, $sql, $params = []) {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchColumn() ?: 0;
}

// 1. Arrivals Today
$kpi_arr_today = (int)getMetric($pdo, "SELECT COUNT(*) FROM reserva_reservations r WHERE r.check_in=? AND r.status IN ('pending','confirmed') AND $activeBookingSql", [$today]);

// 2. Departures Today
$kpi_dep_today = (int)getMetric($pdo, "SELECT COUNT(*) FROM reserva_reservations WHERE check_out = ? AND status = 'checked_in'", [$today]);

// 3. Currently In-House
$kpi_in_house = (int)getMetric($pdo, "SELECT COUNT(DISTINCT room_id) FROM reserva_reservations WHERE status='checked_in'");

// 4. Payments Requiring Attention (Unpaid or partial balances for active/approaching stays)
$kpi_pay_attention = (int)getMetric($pdo, "
    SELECT COUNT(*) FROM reserva_reservations r 
    WHERE $activeBookingSql
    AND (
        r.payment_status != 'paid' 
        OR (SELECT COALESCE(SUM(amount), 0) FROM reserva_payments WHERE reservation_id = r.id AND status = 'paid') < r.total_amount
    )
");

// Total Rooms for capacity context
$total_rooms = (int)getMetric($pdo, "SELECT COUNT(*) FROM reserva_rooms WHERE status != 'hidden'");
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo reservaFaviconLinks('../'); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reservations - RESERVA Front Desk</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Playfair+Display:ital,wght@0,600;0,700;1,600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/style.css?v=<?= time() ?>">
    <style>
        :root {
            --pms-bg: #f8fafc;
            --pms-surface: #ffffff;
            --pms-surface-subtle: #f1f5f9;
            --pms-border: #e2e8f0;
            --pms-border-divider: rgba(0, 0, 0, 0.05);
            --pms-text-main: #0f172a;
            --pms-text-muted: #64748b;
            
            --gold-primary: #c8a951;
            --gold-surface: #faf6eb;
            --gold-border: #e8d7a5;

            --color-vacant: #059669;
            --color-vacant-bg: rgba(5, 150, 105, 0.1);
            --color-vacant-border: rgba(5, 150, 105, 0.2);

            --color-occupied: #2563eb;
            --color-occupied-bg: rgba(37, 99, 235, 0.1);
            --color-occupied-border: rgba(37, 99, 235, 0.2);

            --color-reserved: #d97706;
            --color-reserved-bg: rgba(217, 119, 6, 0.1);
            --color-reserved-border: rgba(217, 119, 6, 0.2);

            --color-used: #dc2626;
            --color-used-bg: rgba(220, 38, 38, 0.1);
            --color-used-border: rgba(220, 38, 38, 0.2);
            --color-dirty: var(--color-used);
            --color-dirty-bg: var(--color-used-bg);
            --color-dirty-border: var(--color-used-border);
            
            --radius-sm: 6px;
            --radius-md: 10px;
            --radius-lg: 14px;
        }

        body {
            background: var(--pms-bg);
            color: var(--pms-text-main);
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            margin: 0;
            padding: 0;
        }

        .res-container {
            max-width: 1440px;
            margin: 0 auto;
            padding: 0 0 48px 0;
        }

        .admin-topbar-floating {
            margin-bottom: 4px !important;
            padding-bottom: 10px !important;
        }

        /* ── HEADER ── */
        .page-header-flex {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin-bottom: 22px;
            gap: 16px;
            flex-wrap: wrap;
        }

        .ph-eyebrow {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.8px;
            color: var(--gold-primary);
            margin-bottom: 4px;
        }

        .ph-title {
            font-family: 'Playfair Display', Georgia, serif;
            font-size: 26px;
            font-weight: 700;
            color: var(--pms-text-main);
            margin: 0;
            line-height: 1.2;
        }

        .ph-subtitle {
            font-size: 13px;
            color: var(--pms-text-muted);
            margin-top: 4px;
        }

        .ph-actions {
            display: flex;
            gap: 10px;
            align-items: center;
        }

        .btn-action-primary {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: #1e1b2e;
            color: #FFFFFF;
            border: 1px solid #1e1b2e;
            padding: 8px 16px;
            border-radius: var(--radius-sm);
            font-size: 13px;
            font-weight: 600;
            text-decoration: none;
            transition: all 0.15s ease;
        }
        .btn-action-primary:hover {
            background: var(--gold-primary);
            border-color: var(--gold-primary);
            color: #1e1b2e;
        }

        .btn-action-secondary {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: var(--pms-surface);
            color: var(--pms-text-main);
            border: 1px solid var(--pms-border);
            padding: 8px 14px;
            border-radius: var(--radius-sm);
            font-size: 13px;
            font-weight: 600;
            text-decoration: none;
            transition: all 0.15s ease;
        }
        .btn-action-secondary:hover {
            background: var(--pms-surface-subtle);
            border-color: #cbd5e1;
        }

        /* ── 1. OPERATIONAL SUMMARY CARDS (4 RESTRAINED, PERFECTLY EQUAL CARDS) ── */
        .metrics-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 16px;
            margin-bottom: 22px;
            align-items: stretch;
        }

        @media (max-width: 1024px) {
            .metrics-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }
        @media (max-width: 600px) {
            .metrics-grid {
                grid-template-columns: 1fr;
            }
        }

        .metric-card {
            background: var(--pms-surface);
            border: 1px solid var(--pms-border);
            border-radius: var(--radius-md);
            padding: 18px 20px;
            box-sizing: border-box;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            align-items: stretch;
            height: 136px;
            min-height: 136px;
            max-height: 136px;
            cursor: pointer;
            position: relative;
            user-select: none;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.02);
            transition: transform 0.18s cubic-bezier(0.16, 1, 0.3, 1),
                        box-shadow 0.18s cubic-bezier(0.16, 1, 0.3, 1),
                        border-color 0.18s cubic-bezier(0.16, 1, 0.3, 1),
                        background-color 0.18s cubic-bezier(0.16, 1, 0.3, 1);
            outline: none;
            text-decoration: none;
        }

        .metric-card:hover {
            border-color: #cbd5e1;
            box-shadow: 0 6px 16px rgba(0, 0, 0, 0.05);
            transform: translateY(-2px);
        }

        .metric-card:active {
            transform: translateY(0);
            box-shadow: 0 2px 6px rgba(0, 0, 0, 0.03);
        }

        .metric-card.selected {
            border-color: #1e1b2e;
            background: #ffffff;
            box-shadow: 0 0 0 2px rgba(30, 27, 46, 0.15), 0 8px 20px rgba(0, 0, 0, 0.06);
        }

        /* Color accents on hover & selected preserving RESERVA palette */
        .metric-card[data-card-filter="arriving_today"]:hover {
            border-color: rgba(37, 99, 235, 0.4);
            box-shadow: 0 6px 16px rgba(37, 99, 235, 0.08);
        }
        .metric-card[data-card-filter="arriving_today"].selected {
            border-color: var(--color-occupied);
            box-shadow: 0 0 0 2px rgba(37, 99, 235, 0.2), 0 8px 20px rgba(37, 99, 235, 0.08);
            background: #ffffff;
        }

        .metric-card[data-card-filter="departures_today"]:hover {
            border-color: rgba(217, 119, 6, 0.4);
            box-shadow: 0 6px 16px rgba(217, 119, 6, 0.08);
        }
        .metric-card[data-card-filter="departures_today"].selected {
            border-color: var(--color-reserved);
            box-shadow: 0 0 0 2px rgba(217, 119, 6, 0.2), 0 8px 20px rgba(217, 119, 6, 0.08);
            background: #ffffff;
        }

        .metric-card[data-card-filter="checked_in"]:hover {
            border-color: rgba(5, 150, 105, 0.4);
            box-shadow: 0 6px 16px rgba(5, 150, 105, 0.08);
        }
        .metric-card[data-card-filter="checked_in"].selected {
            border-color: var(--color-vacant);
            box-shadow: 0 0 0 2px rgba(5, 150, 105, 0.2), 0 8px 20px rgba(5, 150, 105, 0.08);
            background: #ffffff;
        }

        /* Payment Attention - IDENTICAL layout, dimensions & spacing, warning color theme */
        .metric-card.card-warning {
            border-color: var(--color-dirty-border);
            background: #ffffff;
        }

        .metric-card.card-warning:hover {
            border-color: var(--color-dirty);
            box-shadow: 0 6px 16px rgba(220, 38, 38, 0.09);
            transform: translateY(-2px);
        }

        .metric-card.card-warning:active {
            transform: translateY(0);
            box-shadow: 0 2px 6px rgba(220, 38, 38, 0.04);
        }

        .metric-card.card-warning.selected {
            border-color: var(--color-dirty);
            box-shadow: 0 0 0 2px rgba(220, 38, 38, 0.2), 0 8px 20px rgba(220, 38, 38, 0.08);
            background: #ffffff;
        }

        .mc-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            width: 100%;
            height: 28px;
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        .mc-label {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            color: var(--pms-text-muted);
            line-height: 1;
            margin: 0;
            padding: 0;
            white-space: nowrap;
        }

        .mc-icon {
            width: 28px;
            height: 28px;
            border-radius: 7px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            box-sizing: border-box;
        }
        .mc-icon svg {
            width: 14px;
            height: 14px;
            stroke-width: 2;
        }

        .mc-icon.arrivals { background: var(--color-occupied-bg); color: var(--color-occupied); }
        .mc-icon.departures { background: var(--color-reserved-bg); color: var(--color-reserved); }
        .mc-icon.inhouse { background: var(--color-vacant-bg); color: var(--color-vacant); }
        .mc-icon.attention { background: var(--color-dirty-bg); color: var(--color-dirty); }

        .mc-body {
            display: flex;
            align-items: baseline;
            width: 100%;
            height: 32px;
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        .mc-val {
            font-size: 32px;
            font-weight: 800;
            color: var(--pms-text-main);
            line-height: 1;
            margin: 0;
            padding: 0;
            letter-spacing: -0.5px;
        }

        .metric-card.card-warning .mc-val {
            color: var(--color-dirty);
        }

        .mc-desc {
            font-size: 12px;
            color: var(--pms-text-muted);
            line-height: 1.2;
            margin: 0;
            padding: 0;
            width: 100%;
            height: 16px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            box-sizing: border-box;
        }

        /* ── 2. QUICK LIFECYCLE FILTER TABS ── */
        .quick-filter-bar {
            display: flex;
            align-items: center;
            gap: 8px;
            overflow-x: auto;
            padding-bottom: 12px;
            margin-bottom: 14px;
            scrollbar-width: thin;
        }

        .btn-qf-tab {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: var(--pms-surface);
            border: 1px solid var(--pms-border);
            border-radius: 8px;
            padding: 7px 13px;
            font-size: 12px;
            font-weight: 600;
            color: var(--pms-text-muted);
            cursor: pointer;
            white-space: nowrap;
            transition: all 0.15s ease;
        }
        .btn-qf-tab:hover {
            border-color: #cbd5e1;
            color: var(--pms-text-main);
        }
        .btn-qf-tab.active {
            background: #1e1b2e;
            color: #FFFFFF;
            border-color: #1e1b2e;
        }

        .qf-badge {
            font-size: 11px;
            font-weight: 700;
            padding: 1px 6px;
            border-radius: 99px;
            background: var(--pms-surface-subtle);
            color: var(--pms-text-main);
        }
        .btn-qf-tab.active .qf-badge {
            background: rgba(255, 255, 255, 0.2);
            color: #FFFFFF;
        }
        .btn-qf-tab.qf-warning .qf-badge {
            background: var(--color-dirty-bg);
            color: var(--color-dirty);
        }
        .btn-qf-tab.active.qf-warning .qf-badge {
            background: rgba(220, 38, 38, 0.25);
            color: #FFFFFF;
        }
        .btn-qf-tab.active.qf-warning {
            background: var(--color-dirty);
            border-color: var(--color-dirty);
            color: #FFFFFF;
        }

        /* ── 3. SEARCH & ADVANCED FILTERS ROW ── */
        .filter-controls-card {
            background: var(--pms-surface);
            border: 1px solid var(--pms-border);
            border-radius: var(--radius-md);
            padding: 12px 16px;
            margin-bottom: 20px;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.02);
            display: flex;
            gap: 12px;
            align-items: center;
            flex-wrap: wrap;
        }

        .search-box-wrap {
            position: relative;
            flex-grow: 1;
            min-width: 260px;
        }

        .search-box-wrap input {
            width: 100%;
            padding: 9px 14px 9px 36px;
            border: 1px solid var(--pms-border);
            border-radius: var(--radius-sm);
            font-size: 13px;
            background: var(--pms-surface-subtle);
            color: var(--pms-text-main);
            outline: none;
            box-sizing: border-box;
            transition: all 0.15s ease;
        }
        .search-box-wrap input:focus {
            background: #FFFFFF;
            border-color: var(--gold-primary);
            box-shadow: 0 0 0 2px rgba(200, 169, 81, 0.15);
        }

        .search-icon-pos {
            position: absolute;
            left: 11px;
            top: 50%;
            transform: translateY(-50%);
            color: var(--pms-text-muted);
            pointer-events: none;
        }

        .select-filter {
            padding: 8px 28px 8px 12px;
            border: 1px solid var(--pms-border);
            border-radius: var(--radius-sm);
            font-size: 12px;
            font-weight: 600;
            background: var(--pms-surface);
            color: var(--pms-text-main);
            cursor: pointer;
            outline: none;
            transition: all 0.15s ease;
        }
        .select-filter:hover, .select-filter:focus {
            border-color: var(--gold-primary);
        }

        .date-filter-input {
            padding: 8px 12px;
            border: 1px solid var(--pms-border);
            border-radius: var(--radius-sm);
            font-size: 12px;
            font-weight: 500;
            background: var(--pms-surface);
            color: var(--pms-text-main);
            outline: none;
            cursor: pointer;
            transition: all 0.15s ease;
        }
        .date-filter-input:hover, .date-filter-input:focus {
            border-color: var(--gold-primary);
        }

        .btn-clear-filters {
            background: transparent;
            border: 1px dashed var(--pms-border);
            border-radius: var(--radius-sm);
            padding: 8px 12px;
            font-size: 12px;
            font-weight: 600;
            color: var(--pms-text-muted);
            cursor: pointer;
            transition: all 0.15s ease;
        }
        .btn-clear-filters:hover {
            border-color: var(--color-dirty);
            color: var(--color-dirty);
            background: var(--color-dirty-bg);
        }

        /* ── 4. RESERVATIONS TABLE (DOMINANT WORKSPACE) ── */
        .res-table-card {
            background: var(--pms-surface);
            border: 1px solid var(--pms-border);
            border-radius: var(--radius-lg);
            overflow: hidden;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.02);
            position: relative;
        }

        .table-responsive-wrapper {
            overflow-x: auto;
        }

        .table-pms {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
        }

        .table-pms th {
            padding: 13px 18px;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--pms-text-muted);
            border-bottom: 1px solid var(--pms-border);
            background: var(--pms-surface-subtle);
            white-space: nowrap;
        }

        .table-pms td {
            padding: 14px 18px;
            border-bottom: 1px solid var(--pms-border-divider);
            font-size: 13px;
            vertical-align: middle;
            transition: background 0.15s ease;
        }

        .table-pms tbody tr {
            cursor: pointer;
            transition: background 0.15s ease;
        }
        .table-pms tbody tr:hover {
            background: #fcfdfe;
        }
        .table-pms tbody tr.row-today {
            background: #fffdf7;
            border-left: 3px solid var(--gold-primary);
        }

        /* Primary & Secondary Cell Typography */
        .cell-primary {
            font-size: 14px;
            font-weight: 700;
            color: var(--pms-text-main);
            line-height: 1.2;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .cell-secondary {
            font-size: 12px;
            color: var(--pms-text-muted);
            margin-top: 3px;
        }

        /* Semantic Badges */
        .badge-res {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 3px 8px;
            border-radius: 6px;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            white-space: nowrap;
        }
        .badge-res.confirmed { background: var(--color-vacant-bg); color: var(--color-vacant); border: 1px solid var(--color-vacant-border); }
        .badge-res.checked_in { background: var(--color-occupied-bg); color: var(--color-occupied); border: 1px solid var(--color-occupied-border); }
        .badge-res.pending { background: var(--color-reserved-bg); color: var(--color-reserved); border: 1px solid var(--color-reserved-border); }
        .badge-res.completed { background: rgba(100, 116, 139, 0.1); color: #475569; border: 1px solid rgba(100, 116, 139, 0.2); }
        .badge-res.cancelled { background: var(--color-dirty-bg); color: var(--color-dirty); border: 1px solid var(--color-dirty-border); }
        .badge-res.refunded { background: rgba(124, 58, 237, 0.1); color: #7c3aed; border: 1px solid rgba(124, 58, 237, 0.2); }

        /* Payment Status Chips */
        .pay-badge {
            display: inline-block;
            padding: 2px 7px;
            border-radius: 4px;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 0.2px;
        }
        .pay-badge.paid { background: var(--color-vacant-bg); color: var(--color-vacant); }
        .pay-badge.partial { background: var(--color-reserved-bg); color: var(--color-reserved); }
        .pay-badge.unpaid { background: var(--color-dirty-bg); color: var(--color-dirty); }
        .pay-badge.refunded { background: rgba(124, 58, 237, 0.1); color: #7c3aed; }

        /* Stay Status Badges */
        .stay-tag {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-size: 12px;
            font-weight: 600;
        }
        .stay-tag.today-arrive { color: var(--color-occupied); font-weight: 700; }
        .stay-tag.today-depart { color: var(--color-reserved); font-weight: 700; }
        .stay-tag.in-house { color: var(--color-vacant); }
        .stay-tag.upcoming { color: var(--pms-text-muted); }
        .stay-tag.overdue { color: var(--color-dirty); font-weight: 700; }
        .stay-tag.completed { color: #64748b; }
        .stay-tag.cancelled { color: #94a3b8; }

        .tag-today-pill {
            background: #1e1b2e;
            color: #FFFFFF;
            font-size: 9px;
            font-weight: 800;
            padding: 1px 5px;
            border-radius: 3px;
            letter-spacing: 0.4px;
        }

        /* Actions Column */
        .action-cell-flex {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 8px;
            position: relative;
        }

        .btn-table-primary {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 5px;
            padding: 6px 12px;
            border-radius: var(--radius-sm);
            font-size: 12px;
            font-weight: 600;
            background: var(--pms-surface-subtle);
            border: 1px solid var(--pms-border);
            color: var(--pms-text-main);
            cursor: pointer;
            white-space: nowrap;
            transition: all 0.15s ease;
        }
        .btn-table-primary:hover {
            border-color: var(--gold-primary);
            color: var(--gold-primary);
            background: #FFFFFF;
        }
        .btn-table-primary.gold {
            background: #1e1b2e;
            color: #FFFFFF;
            border-color: #1e1b2e;
        }
        .btn-table-primary.gold:hover {
            background: var(--gold-primary);
            border-color: var(--gold-primary);
            color: #1e1b2e;
        }

        .btn-table-overflow {
            width: 30px;
            height: 30px;
            border-radius: var(--radius-sm);
            border: 1px solid var(--pms-border);
            background: var(--pms-surface);
            color: var(--pms-text-muted);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            transition: all 0.15s ease;
            font-size: 14px;
            line-height: 1;
        }
        .btn-table-overflow:hover {
            border-color: var(--gold-primary);
            color: var(--gold-primary);
        }

        /* Overflow Dropdown Menu */
        .action-cell-flex:has(.btn-booking-addons) { flex-wrap: wrap; }
        .btn-booking-addons { display:inline-flex; align-items:center; min-height:44px; text-decoration:none; white-space:nowrap; }
        .overflow-dropdown-menu {
            display: none;
            position: absolute;
            right: 0;
            top: calc(100% + 4px);
            background: #FFFFFF;
            border: 1px solid var(--pms-border);
            border-radius: var(--radius-sm);
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.1);
            width: 180px;
            z-index: 100;
            padding: 4px;
        }
        .overflow-dropdown-menu.show {
            display: block;
        }

        .dropdown-menu-item {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 8px 10px;
            border-radius: 4px;
            font-size: 12px;
            font-weight: 500;
            color: var(--pms-text-main);
            text-decoration: none;
            background: transparent;
            border: none;
            width: 100%;
            text-align: left;
            cursor: pointer;
            box-sizing: border-box;
            transition: background 0.12s ease;
        }
        .dropdown-menu-item:hover {
            background: var(--pms-surface-subtle);
            color: var(--gold-primary);
        }
        .dropdown-menu-item.danger {
            color: var(--color-dirty);
        }
        .dropdown-menu-item.danger:hover {
            background: var(--color-dirty-bg);
        }

        /* ── EXPANDED ROW (INLINE DETAILS) ── */
        .expanded-row {
            display: none;
        }
        .expanded-row.show {
            display: table-row;
        }
        .expanded-card {
            margin: 12px 18px 16px 18px;
            background: var(--pms-surface-subtle);
            border: 1px solid var(--pms-border);
            border-radius: var(--radius-md);
            padding: 20px;
        }

        .ec-grid {
            display: grid;
            grid-template-columns: 2fr 1.2fr 1fr;
            gap: 24px;
        }
        @media (max-width: 1024px) {
            .ec-grid {
                grid-template-columns: 1fr;
            }
        }

        .ec-section-title {
            font-size: 11px;
            text-transform: uppercase;
            font-weight: 700;
            letter-spacing: 0.5px;
            color: var(--pms-text-muted);
            margin-bottom: 10px;
            border-bottom: 1px solid var(--pms-border-divider);
            padding-bottom: 6px;
        }

        .dl-grid {
            display: grid;
            grid-template-columns: 110px 1fr;
            gap: 6px 12px;
            font-size: 12px;
            margin: 0;
        }
        .dl-grid dt {
            color: var(--pms-text-muted);
        }
        .dl-grid dd {
            color: var(--pms-text-main);
            font-weight: 600;
            margin: 0;
        }

        .receipt-table {
            width: 100%;
            font-size: 12px;
            border-collapse: collapse;
        }
        .receipt-table td {
            padding: 6px 0;
            border-bottom: 1px dashed var(--pms-border);
        }
        .receipt-table tr:last-child td {
            border-bottom: none;
        }
        .receipt-table .rt-amount {
            text-align: right;
            font-weight: 600;
        }
        .receipt-table .rt-total {
            font-size: 14px;
            font-weight: 700;
            border-top: 2px solid var(--pms-border);
            padding-top: 10px;
            margin-top: 4px;
        }

        /* Timeline */
        .timeline-list {
            position: relative;
            padding-left: 18px;
            margin-top: 6px;
        }
        .timeline-list::before {
            content: '';
            position: absolute;
            left: 5px;
            top: 4px;
            bottom: 4px;
            width: 2px;
            background: var(--pms-border);
        }
        .tl-entry {
            position: relative;
            margin-bottom: 12px;
        }
        .tl-entry:last-child {
            margin-bottom: 0;
        }
        .tl-dot {
            position: absolute;
            left: -18px;
            top: 4px;
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background: var(--gold-primary);
            border: 2px solid #FFFFFF;
        }
        .tl-dot.danger { background: var(--color-dirty); }
        .tl-title { font-size: 12px; font-weight: 600; color: var(--pms-text-main); }
        .tl-time { font-size: 10px; color: var(--pms-text-muted); }

        /* Mobile Card Styles (<768px) */
        @media (max-width: 768px) {
            .table-pms thead { display: none; }
            .table-pms, .table-pms tbody, .table-pms tr, .table-pms td {
                display: block;
                width: 100%;
                box-sizing: border-box;
            }
            .table-pms tbody tr {
                margin-bottom: 14px;
                border: 1px solid var(--pms-border);
                border-radius: var(--radius-md);
                background: #FFFFFF;
                padding: 14px;
            }
            .table-pms td {
                padding: 6px 0;
                border: none;
            }
            .table-pms td:first-child {
                border-bottom: 1px solid var(--pms-border-divider);
                padding-bottom: 10px;
                margin-bottom: 8px;
            }
            .table-pms td:last-child {
                border-top: 1px solid var(--pms-border-divider);
                padding-top: 10px;
                margin-top: 8px;
            }
            .action-cell-flex {
                justify-content: space-between;
            }
            .btn-table-primary {
                flex-grow: 1;
            }
        }

        /* Modal Overlay */
        .modal-overlay.action-modal {
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.4);
            backdrop-filter: blur(2px);
            z-index: 9999;
            display: none;
            align-items: center;
            justify-content: center;
            padding: 16px;
        }
        .modal-overlay.action-modal.show {
            display: flex;
        }

        .modal-box-clean {
            background: #FFFFFF;
            border-radius: var(--radius-lg);
            width: 100%;
            max-width: 420px;
            padding: 24px;
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.15);
            text-align: center;
        }
        .modal-icon-circle {
            width: 54px;
            height: 54px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 14px auto;
        }
        .modal-icon-circle.blue { background: var(--color-occupied-bg); color: var(--color-occupied); }
        .modal-icon-circle.green { background: var(--color-vacant-bg); color: var(--color-vacant); }
        .modal-icon-circle.red { background: var(--color-dirty-bg); color: var(--color-dirty); }

        .spinner {
            width: 28px;
            height: 28px;
            border: 3px solid var(--pms-border);
            border-top-color: var(--gold-primary);
            border-radius: 50%;
            animation: spin 0.8s linear infinite;
        }
        @keyframes spin { to { transform: rotate(360deg); } }
    </style>
</head>
<body>

<div class="admin-layout">
    <?php include 'sidebar.php'; ?>
    <div class="admin-content" id="admin-main">
        <div class="res-container">
            
            <!-- PAGE HEADER -->
            <header class="page-header-flex">
                <div>
                    <div class="ph-eyebrow" style="color: #C8A951 !important;">FRONT DESK OPERATIONS</div>
                    <h1 class="ph-title">Reservations</h1>
                    <div class="ph-subtitle">Manage bookings, arrivals, departures, payments, and guest stays.</div>
                </div>
                <div class="ph-actions">
                    <a href="walkin.php" class="btn-action-primary">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                        <span>Walk-in check-in</span>
                    </a>

                    <div class="admin-desktop-notif-host" id="adminDesktopNotifHost">
                        <?php include '../includes/notifications_dropdown.php'; ?>
                    </div>
                </div>
            </header>

            <?php if (isset($_GET['msg']) && $_GET['msg'] === 'updated'): ?>
                <div style="background:var(--color-vacant-bg); border:1px solid var(--color-vacant-border); color:var(--color-vacant); padding:10px 14px; border-radius:8px; font-size:13px; font-weight:600; margin-bottom:18px; display:flex; align-items:center; gap:8px;">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                    <span>Reservation record updated successfully.</span>
                </div>
            <?php endif; ?>

            <?php if (!empty($_SESSION['reservation_error'])): ?>
                <p role="alert"><?= htmlspecialchars($_SESSION['reservation_error']) ?></p>
                <?php unset($_SESSION['reservation_error']); ?>
            <?php endif; ?>

            <!-- 1. OPERATIONAL SUMMARY METRICS (4 RESTRAINED, PERFECTLY EQUAL CARDS) -->
            <section class="metrics-grid">
                <!-- Arrivals Today -->
                <div data-admin-enter class="metric-card" data-card-filter="arriving_today" onclick="applyQuickFilter('arriving_today')" title="Filter: Arrivals Today">
                    <div class="mc-header">
                        <span class="mc-label">Arrivals Today</span>
                        <div class="mc-icon arrivals">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><polyline points="10 17 15 12 10 7"/><line x1="15" y1="12" x2="3" y2="12"/></svg>
                        </div>
                    </div>
                    <div class="mc-body">
                        <div class="mc-val" id="metricArrToday"><span data-admin-count="<?= (float) ($kpi_arr_today) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($kpi_arr_today))[1] ?? '') ?>"><?= $kpi_arr_today ?></span></div>
                    </div>
                    <div class="mc-desc">Scheduled for check-in</div>
                </div>

                <!-- Departures Today -->
                <div data-admin-enter class="metric-card" data-card-filter="departures_today" onclick="applyQuickFilter('departures_today')" title="Filter: Departures Today">
                    <div class="mc-header">
                        <span class="mc-label">Departures Today</span>
                        <div class="mc-icon departures">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
                        </div>
                    </div>
                    <div class="mc-body">
                        <div class="mc-val" id="metricDepToday"><span data-admin-count="<?= (float) ($kpi_dep_today) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($kpi_dep_today))[1] ?? '') ?>"><?= $kpi_dep_today ?></span></div>
                    </div>
                    <div class="mc-desc">Scheduled for check-out</div>
                </div>

                <!-- Currently In-House -->
                <div data-admin-enter class="metric-card" data-card-filter="checked_in" onclick="applyQuickFilter('checked_in')" title="Filter: Currently In-House">
                    <div class="mc-header">
                        <span class="mc-label">Currently In-House</span>
                        <div class="mc-icon inhouse">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                        </div>
                    </div>
                    <div class="mc-body">
                        <div class="mc-val" id="metricInHouse"><span data-admin-count="<?= (float) ($kpi_in_house) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($kpi_in_house))[1] ?? '') ?>"><?= $kpi_in_house ?></span></div>
                    </div>
                    <div class="mc-desc">Active guests on property</div>
                </div>

                <!-- Payments Requiring Attention -->
                <div data-admin-enter class="metric-card <?= $kpi_pay_attention > 0 ? 'card-warning' : '' ?>" data-card-filter="needs_payment" onclick="applyQuickFilter('needs_payment')" title="Filter: Needs Payment">
                    <div class="mc-header">
                        <span class="mc-label">Payment Attention</span>
                        <div class="mc-icon attention">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                        </div>
                    </div>
                    <div class="mc-body">
                        <div class="mc-val" id="metricPayAttention"><span data-admin-count="<?= (float) ($kpi_pay_attention) ?>" data-admin-format="number" data-admin-decimals="<?= strlen(explode('.', (string) ($kpi_pay_attention))[1] ?? '') ?>"><?= $kpi_pay_attention ?></span></div>
                    </div>
                    <div class="mc-desc">Unpaid or partial balances</div>
                </div>
            </section>

            <!-- 2. QUICK LIFECYCLE FILTER TABS -->
            <section class="quick-filter-bar" id="quickFilterBar">
                <button type="button" class="btn-qf-tab active" data-filter="all" onclick="applyQuickFilter('all')">
                    <span>All</span>
                    <span class="qf-badge" id="badgeAll">...</span>
                </button>
                <button type="button" class="btn-qf-tab" data-filter="arriving_today" onclick="applyQuickFilter('arriving_today')">
                    <span>Arriving Today</span>
                    <span class="qf-badge" id="badgeArriving">0</span>
                </button>
                <button type="button" class="btn-qf-tab" data-filter="checked_in" onclick="applyQuickFilter('checked_in')">
                    <span>Checked In</span>
                    <span class="qf-badge" id="badgeCheckedIn">...</span>
                </button>
                <button type="button" class="btn-qf-tab" data-filter="upcoming" onclick="applyQuickFilter('upcoming')">
                    <span>Upcoming</span>
                    <span class="qf-badge" id="badgeUpcoming">...</span>
                </button>
                <button type="button" class="btn-qf-tab qf-warning" data-filter="needs_payment" onclick="applyQuickFilter('needs_payment')">
                    <span>Needs Payment</span>
                    <span class="qf-badge" id="badgeNeedsPayment">...</span>
                </button>
                <button type="button" class="btn-qf-tab" data-filter="completed" onclick="applyQuickFilter('completed')">
                    <span>Completed</span>
                    <span class="qf-badge" id="badgeCompleted">...</span>
                </button>
                <button type="button" class="btn-qf-tab" data-filter="cancelled" onclick="applyQuickFilter('cancelled')">
                    <span>Cancelled</span>
                    <span class="qf-badge" id="badgeCancelled">...</span>
                </button>
            </section>

            <!-- 3. SEARCH & ADVANCED FILTERS BAR -->
            <section data-admin-enter class="filter-controls-card">
                <div class="search-box-wrap">
                    <svg class="search-icon-pos" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    <input type="text" id="searchInput" placeholder="Search guest, reservation ID, email, or room...">
                </div>

                <button type="button" class="filters-toggle" aria-controls="advancedFilters" aria-expanded="false">Filters</button>
                <div class="advanced-filters" id="advancedFilters">
                <select class="select-filter" id="filterStatus">
                    <option value="">Lifecycle Status (All)</option>
                    <option value="pending">Pending</option>
                    <option value="confirmed">Confirmed</option>
                    <option value="checked_in">Checked In</option>
                    <option value="completed">Completed</option>
                    <option value="cancelled">Cancelled</option>
                </select>

                <select class="select-filter" id="filterPayment">
                    <option value="">Payment Status (All)</option>
                    <option value="paid">Fully Paid</option>
                    <option value="partial">Partial / Downpayment</option>
                    <option value="pending">Unpaid</option>
                    <option value="refunded">Refunded</option>
                </select>

                <select class="select-filter" id="filterSource">
                    <option value="">Booking Source (All)</option>
                    <option value="online">Website</option>
                    <option value="walkin">Walk-in</option>
                    <option value="admin">Front Desk</option>
                </select>

                <input type="date" class="date-filter-input" id="filterDate" title="Stay Date">

                <button type="button" class="btn-clear-filters" onclick="resetAllFilters()">
                    <span>Reset Filters</span>
                </button>
                </div>
            </section>

            <!-- 4. RESERVATION TABLE CONTAINER -->
            <div data-admin-enter class="res-table-card">
                <div class="loader-overlay" id="tableLoader" style="position:absolute; width:100%; height:100%; background:rgba(255,255,255,0.7); display:none; z-index:50; justify-content:center; align-items:center;">
                    <div class="spinner"></div>
                </div>

                <div class="table-responsive-wrapper">
                    <table class="table-pms" id="resTable">
                        <thead>
                            <tr>
                                <th>Guest</th>
                                <th>Stay Details</th>
                                <th>Financials / Payment</th>
                                <th>Reservation Status</th>
                                <th>Stay / Check-in-Out</th>
                                <th style="text-align: right;">Actions</th>
                            </tr>
                        </thead>
                        <tbody id="tableBody">
                            <!-- Rendered asynchronously via JS -->
                        </tbody>
                    </table>
                </div>

                <div class="pms-footer" style="padding: 14px 18px; border-top: 1px solid var(--pms-border-divider); display: flex; justify-content: space-between; align-items: center; background: #FFFFFF;">
                    <div class="pms-summary" id="tableSummary" style="font-size:12px; color:var(--pms-text-muted); font-weight:500;">Loading reservations...</div>
                    <div class="pms-pagination" id="tablePagination" style="display:flex; gap:4px;"></div>
                </div>
            </div>

        </div>
    </div>
</div>

<!-- ACTION CONFIRMATION MODAL -->
<div class="modal-overlay action-modal" id="actionModal">
    <div class="modal-box-clean">
        <div class="modal-icon-circle blue" id="actionModalIcon">
            <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" id="actionModalSvg"></svg>
        </div>
        <h2 style="font-size: 18px; font-weight: 800; margin: 0 0 6px 0; color: var(--pms-text-main);" id="actionModalTitle">Action Title</h2>
        <div style="font-size: 13px; color: var(--pms-text-muted); margin-bottom: 20px; line-height: 1.4;" id="actionModalDesc">Action description here.</div>
        
        <div style="background: var(--pms-surface-subtle); border: 1px solid var(--pms-border); border-radius: 8px; padding: 12px 14px; text-align: left; margin-bottom: 20px;">
            <div class="dl-grid" style="margin:0;">
                <dt>Guest</dt><dd id="amGuest">-</dd>
                <dt>Room</dt><dd id="amRoom">-</dd>
                <dt>Balance</dt><dd id="amBalance" style="color: var(--color-dirty);">₱0.00</dd>
            </div>
        </div>

        <form id="executeActionForm" method="POST">
            <p id="amActionFeedback" class="admin-alert admin-alert-error" role="alert" tabindex="-1" hidden></p>
            <input type="hidden" name="csrf" value="<?= htmlspecialchars(discountCsrf()) ?>">
            <input type="hidden" name="id" id="amId">
            <input type="hidden" name="action" id="amAction">
            
            <input type="hidden" name="payment_method" value="Front Desk">
            <input type="hidden" name="ref_number" value="">

            <div id="amCancelReasonWrapper" style="display:none; text-align:left; margin-bottom: 18px;">
                <label style="font-size: 12px; font-weight: 600; color: var(--pms-text-muted); margin-bottom: 6px; display:block;">Reason for Cancellation</label>
                <input type="text" name="cancel_reason" id="amReason" class="form-control" style="width:100%; padding: 8px 12px; border: 1px solid var(--pms-border); border-radius: 6px; font-size:13px;" placeholder="Optional reason...">
            </div>
            
            <div style="display: flex; gap: 10px;">
                <button type="button" class="btn-action-secondary" style="flex: 1; justify-content:center;" onclick="closeActionModal()">Cancel</button>
                <button type="submit" class="btn-action-primary" style="flex: 1; justify-content:center;" id="amConfirmBtn">Confirm Action</button>
            </div>
        </form>
    </div>
</div>

<script>
let state = {
    quick_filter: new URLSearchParams(location.search).get('quick_filter') || 'all',
    status: '',
    search: new URLSearchParams(location.search).get('search') || '',
    payment_status: '',
    booking_source: '',
    date: '',
    page: 1
};
let debounceTimeout;
let currentData = [];

let reservationRequest=null,reservationRequestVersion=0;
// DOM Elements
const tbody = document.getElementById('tableBody');
const loader = document.getElementById('tableLoader');
document.getElementById('searchInput').value=state.search;
document.querySelectorAll('.btn-qf-tab').forEach(button=>button.classList.toggle('active',button.dataset.filter===state.quick_filter));

// Search input debounce
document.getElementById('searchInput').addEventListener('input', (e) => {
    clearTimeout(debounceTimeout);
    debounceTimeout = setTimeout(() => {
        state.search = e.target.value.trim();
        state.page = 1;
        fetchData();
    }, 350);
});

// Advanced Filter Dropdowns
['filterStatus', 'filterPayment', 'filterSource', 'filterDate'].forEach(id => {
    document.getElementById(id).addEventListener('change', (e) => {
        const key = id === 'filterStatus' ? 'status' :
                    id === 'filterPayment' ? 'payment_status' :
                    id === 'filterSource' ? 'booking_source' : 'date';
        state[key] = e.target.value;
        state.page = 1;
        fetchData();
    });
});

// Quick Lifecycle Filter Tab click
function applyQuickFilter(filterKey) {
    if (state.quick_filter === filterKey && filterKey !== 'all') {
        filterKey = 'all';
    }
    state.quick_filter = filterKey;
    state.page = 1;
    
    // Update active class on tab buttons
    document.querySelectorAll('.btn-qf-tab').forEach(btn => {
        if (btn.getAttribute('data-filter') === filterKey) {
            btn.classList.add('active');
        } else {
            btn.classList.remove('active');
        }
    });

    // Update selected class on metric cards
    document.querySelectorAll('.metric-card').forEach(card => {
        if (card.getAttribute('data-card-filter') === filterKey) {
            card.classList.add('selected');
        } else {
            card.classList.remove('selected');
        }
    });

    fetchData();
}

function resetAllFilters() {
    state = {
        quick_filter: 'all',
        status: '',
        search: '',
        payment_status: '',
        booking_source: '',
        date: '',
        page: 1
    };
    document.getElementById('searchInput').value = '';
    document.getElementById('filterStatus').value = '';
    document.getElementById('filterPayment').value = '';
    document.getElementById('filterSource').value = '';
    document.getElementById('filterDate').value = '';
    
    document.querySelectorAll('.btn-qf-tab').forEach(btn => {
        if (btn.getAttribute('data-filter') === 'all') btn.classList.add('active');
        else btn.classList.remove('active');
    });

    document.querySelectorAll('.metric-card').forEach(card => {
        card.classList.remove('selected');
    });

    fetchData();
}

function fetchData() {
    loader.style.display = 'flex';
    const params = new URLSearchParams();
    for (const k in state) {
        if (state[k]) params.append(k, state[k]);
    }
    
    reservationRequest?.abort(); reservationRequest=new AbortController();
    const requestVersion=++reservationRequestVersion;
    fetch(`ajax_reservations.php?${params.toString()}`,{signal:reservationRequest.signal})
        .then(res => {if(!res.ok)throw new Error('Unable to load reservations.');return res.json();})
        .then(data => {
            if(requestVersion!==reservationRequestVersion)return;
            currentData = data.data || [];
            renderTable(currentData);
            renderPagination(data.page, data.totalPages, data.total);
            
            // Update Quick Filter Counts & Metric Cards
            if (data.quick_counts) {
                const qc = data.quick_counts;
                if (document.getElementById('badgeAll')) document.getElementById('badgeAll').innerText = qc.all;
                if (document.getElementById('badgeArriving')) document.getElementById('badgeArriving').innerText = qc.arriving_today;
                if (document.getElementById('badgeCheckedIn')) document.getElementById('badgeCheckedIn').innerText = qc.checked_in;
                if (document.getElementById('badgeUpcoming')) document.getElementById('badgeUpcoming').innerText = qc.upcoming;
                if (document.getElementById('badgeNeedsPayment')) document.getElementById('badgeNeedsPayment').innerText = qc.needs_payment;
                if (document.getElementById('badgeCompleted')) document.getElementById('badgeCompleted').innerText = qc.completed;
                if (document.getElementById('badgeCancelled')) document.getElementById('badgeCancelled').innerText = qc.cancelled;

                // Sync metric cards
                if (document.getElementById('metricArrToday')) document.getElementById('metricArrToday').innerText = qc.arriving_today;
                if (document.getElementById('metricDepToday')) document.getElementById('metricDepToday').innerText = qc.departures_today;
                if (document.getElementById('metricInHouse')) document.getElementById('metricInHouse').innerText = qc.checked_in;
                if (document.getElementById('metricPayAttention')) document.getElementById('metricPayAttention').innerText = qc.needs_payment;
            }

            loader.style.display = 'none';
        })
        .catch(err => {
            if(err.name==='AbortError'||requestVersion!==reservationRequestVersion)return;
            console.error(err);
            tbody.innerHTML = '<tr><td colspan="6" style="text-align:center; color:#DC2626; padding:40px;">Unable to load reservations. <button type="button" class="btn-table-primary" id="retryReservations">Retry</button></td></tr>';
            loader.style.display = 'none';
            document.getElementById('retryReservations')?.addEventListener('click',()=>fetchData());
        });
}

function renderTable(rows) {
    if (rows.length === 0) {
        tbody.innerHTML = `
            <tr>
                <td colspan="6" style="text-align:center; padding: 60px 24px;">
                    <div style="font-size: 32px; margin-bottom: 8px;">📋</div>
                    <div style="font-weight:700; font-size:16px; color:var(--pms-text-main); margin-bottom:4px;">No reservations found</div>
                    <div style="color:var(--pms-text-muted); font-size:13px; margin-bottom:16px;">No reservations match the selected filters or search terms.</div>
                    <button type="button" class="btn-action-secondary" onclick="resetAllFilters()">
                        <span>Clear Filters</span>
                    </button>
                </td>
            </tr>
        `;
        return;
    }

    const formatCurrency = val => '₱' + parseFloat(val).toLocaleString('en-US', {minimumFractionDigits: 2});
    const formatDate = d => new Date(d).toLocaleDateString('en-US', {month: 'short', day: 'numeric'});
    const formatLabel = s => s.split('_').map(w => w.charAt(0).toUpperCase() + w.slice(1)).join(' ');

    tbody.innerHTML = rows.map(r => {
        const trId = `res_${r.id}`;
        const total = parseFloat(r.total_amount) || 0;
        const paid = parseFloat(r.amount_paid) || 0;
        const balance = parseFloat(r.balance) || 0;

        // Tags
        const tagsHtml = (r.tags || []).map(t => `<span class="tag-chip tag-${t.type}" style="display:inline-block; padding:2px 7px; border-radius:4px; font-size:10px; font-weight:600; margin-right:4px;">${t.label}</span>`).join('');

        // Row Highlight if arriving/departing TODAY
        const isTodayRow = r.is_today ? 'row-today' : '';

        return `
        <tr class="${isTodayRow}" onclick="toggleExpand('${trId}', event)">
            <!-- 1. GUEST -->
            <td>
                <div class="cell-primary">
                    <span>👤</span>
                    <span>${escapeHtml(r.guest)}</span>
                </div>
                <div class="cell-secondary">
                    <span>ID: RES-${String(r.id).padStart(6, '0')}</span>
                    ${r.phone ? ` · <span>${escapeHtml(r.phone)}</span>` : (r.email ? ` · <span>${escapeHtml(r.email)}</span>` : '')}
                </div>
            </td>

            <!-- 2. STAY -->
            <td>
                <div class="cell-primary">
                    <span>Room ${escapeHtml(r.room_number)}</span>
                    <span style="font-weight:500; font-size:12px; color:var(--pms-text-muted);">· ${escapeHtml(r.room_type)}</span>
                </div>
                <div class="cell-secondary">
                    <span>${escapeHtml(r.arrival_display)} → ${escapeHtml(r.departure_display)}</span>
                    <span>· <strong>${escapeHtml(r.stay_label || (r.nights + ' nights'))}</strong></span>
                </div>
            </td>

            <!-- 3. FINANCIALS / PAYMENT -->
            <td>
                <div class="cell-primary">
                    <span>${formatCurrency(total)}</span>
                </div>
                <div class="cell-secondary" style="margin-bottom:4px;">
                    ${balance > 0 ? `<span>Balance: <strong>${formatCurrency(balance)}</strong></span>` : `<span style="color:var(--color-vacant);">Paid: ${formatCurrency(paid)}</span>`}
                </div>
                <div>
                    <span class="pay-badge ${r.computed_payment_status}">
                        ${r.payment_badge_label}
                    </span>
                </div>
            </td>

            <!-- 4. RESERVATION STATUS -->
            <td>
                <span class="badge-res ${r.status}">
                    ${formatLabel(r.status)}
                </span>
            </td>

            <!-- 5. STAY / CHECK-IN-OUT STATUS -->
            <td>
                <div class="stay-tag ${r.stay_status_badge}">
                    ${r.is_today ? `<span class="tag-today-pill">TODAY</span>` : ''}
                    <span>${r.stay_status_label}</span>
                </div>
                ${r.checked_in_at && r.status === 'checked_in' ? `<div style="font-size:11px; color:var(--pms-text-muted); margin-top:2px;">In since ${new Date(r.checked_in_at).toLocaleDateString('en-US', {month:'short', day:'numeric'})}</div>` : ''}
            </td>

            <!-- 6. ACTIONS -->
            <td>
                <div class="action-cell-flex" onclick="event.stopPropagation()">
                    ${r.status === 'checked_in' && !Number(r.needs_review || 0) ? `<a class="btn-table-primary btn-booking-addons" href="amenities.php?reservation_id=${Number(r.id)}" aria-label="Add-ons for ${escapeHtml(r.guest)}">Add-ons</a>` : ''}
                    ${getPrimaryActionBtn(r)}
                    
                    <div style="position:relative;">
                        <button type="button" class="btn-table-overflow" onclick="toggleMenu(event, ${r.id})" title="More Options">•••</button>
                        <div class="overflow-dropdown-menu" id="menu_${r.id}">
                            <button type="button" class="dropdown-menu-item" onclick="toggleExpand('${trId}'); closeAllMenus();">
                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                                <span>View Details</span>
                            </button>
                            <button type="button" class="dropdown-menu-item" onclick="printReceipt(event, ${r.id})">
                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
                                <span>Print Receipt</span>
                            </button>
                            ${r.status === 'pending' ? `
                                <button type="button" class="dropdown-menu-item" onclick="promptAction(event, ${r.id}, 'confirm')">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
                                    <span>Confirm Booking</span>
                                </button>
                            ` : ''}
                            ${['pending', 'confirmed'].includes(r.status) ? `
                                <button type="button" class="dropdown-menu-item danger" onclick="promptAction(event, ${r.id}, 'cancel')">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                                    <span>Cancel Booking</span>
                                </button>
                            ` : ''}
                            ${['cancelled', 'completed', 'checked_out'].includes(r.status) && paid > 0 && r.payment_status !== 'refunded' ? `
                                <button type="button" class="dropdown-menu-item danger" onclick="promptAction(event, ${r.id}, 'refund')">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"/><path d="M8 16H3v5"/></svg>
                                    <span>Issue Refund</span>
                                </button>
                            ` : ''}
                        </div>
                    </div>
                </div>
            </td>
        </tr>

        <!-- Expanded Details Card -->
        <tr class="expanded-row" id="expand_${trId}">
            <td colspan="6" style="padding:0; border:none; cursor:default;">
                <div class="expanded-card">
                    <div style="margin-bottom: 14px;">${tagsHtml}</div>
                    <div class="ec-grid">
                        <!-- Guest Info -->
                        <div>
                            <div class="ec-section-title">Guest & Reservation Info</div>
                            <dl class="dl-grid">
                                <dt>Guest Name</dt><dd>${escapeHtml(r.guest)}</dd>
                                <dt>Email</dt><dd>${escapeHtml(r.email)}</dd>
                                <dt>Phone</dt><dd>${escapeHtml(r.phone || 'N/A')}</dd>
                                <dt>Source</dt><dd>${formatLabel(r.booking_type || 'Website')}</dd>
                                <dt>Room Assigned</dt><dd>Room ${escapeHtml(r.room_number)} (${escapeHtml(r.room_type)})</dd>
                                <dt>Check-in</dt><dd>${escapeHtml(r.arrival_display)}</dd>
                                <dt>Check-out</dt><dd>${escapeHtml(r.departure_display)} (${escapeHtml(r.stay_label)})</dd>
                            </dl>
                        </div>

                        <!-- Financial Summary -->
                        <div>
                            <div class="ec-section-title">Financial Summary</div>
                            <p>Complimentary breakfast for 2 included per room.</p>
                            ${r.status === 'checked_in' ? `<p><a class="btn-table-primary" href="amenities.php?reservation_id=${r.id}">Add Items / Services &amp; Settle Balance</a></p>` : ''}
                            <table class="receipt-table">
                                <tr>
                                    <td>Room (${escapeHtml(r.stay_label)})</td>
                                    <td class="rt-amount">${formatCurrency(r.room_rate_total)}</td>
                                </tr>
                                ${r.discount_amount > 0 ? `<tr><td style="color:#059669;">Discount (${formatLabel(r.discount_type)})</td><td class="rt-amount" style="color:#059669;">-${formatCurrency(r.discount_amount)}</td></tr>` : ''}
                                ${(r.addons || []).map(a => `<tr><td>${escapeHtml(a.name)} (x${a.quantity})</td><td class="rt-amount">+${formatCurrency(a.subtotal)}</td></tr>`).join('')}
                                <tr>
                                    <td class="rt-total">Total Amount</td>
                                    <td class="rt-amount rt-total">${formatCurrency(r.total_amount)}</td>
                                </tr>
                                <tr>
                                    <td style="color:var(--pms-text-muted); padding-top:8px;">Amount Paid (${escapeHtml(r.payment_method)})</td>
                                    <td class="rt-amount" style="color:var(--pms-text-muted); padding-top:8px;">${formatCurrency(r.amount_paid)}</td>
                                </tr>
                                <tr>
                                    <td style="font-weight:700; color:${balance > 0 ? 'var(--color-dirty)' : 'var(--color-vacant)'};">Remaining Balance</td>
                                    <td class="rt-amount" style="font-weight:700; color:${balance > 0 ? 'var(--color-dirty)' : 'var(--color-vacant)'};">${formatCurrency(r.balance)}</td>
                                </tr>
                            </table>
                        </div>

                        <!-- Timeline -->
                        <div>
                            <div class="ec-section-title">Booking Timeline</div>
                            <div class="timeline-list">
                                ${(r.timeline || []).map(t => `
                                    <div class="tl-entry">
                                        <div class="tl-dot ${t.status}"></div>
                                        <div class="tl-title">${escapeHtml(t.title)}</div>
                                        <div class="tl-time">${escapeHtml(t.time)}</div>
                                    </div>
                                `).join('')}
                            </div>
                        </div>
                    </div>
                </div>
            </td>
        </tr>
        `;
    }).join('');
}

function getPrimaryActionBtn(r) {
    if(r.actionable===false && ['pending','confirmed'].includes(r.status))return `<button type="button" class="btn-table-primary" onclick="toggleExpand('res_${r.id}')">Review booking</button>`;
    if (r.needs_review) return `<button type="button" class="btn-table-primary" onclick="toggleExpand('res_${r.id}')">Review booking</button>`;
    if (r.status === 'confirmed') {
        return `<button type="button" class="btn-table-primary gold" onclick="promptAction(event, ${r.id}, 'checkin')">Check In</button>`;
    }
    if (r.status === 'checked_in') {
        return `<button type="button" class="btn-table-primary gold" onclick="promptAction(event, ${r.id}, 'checkout')">Check Out</button>`;
    }
    if (r.status === 'pending') {
        return `<button type="button" class="btn-table-primary gold" onclick="promptAction(event, ${r.id}, 'confirm')">Confirm Booking</button>`;
    }
    return `<button type="button" class="btn-table-primary" onclick="toggleExpand('res_${r.id}')">View Details</button>`;
}

function printReceipt(e, id) {
    e.stopPropagation();
    closeAllMenus();
    const r = currentData.find(d => d.id == id);
    if (!r) return;
    
    const rowId = `expand_res_${id}`;
    const expandRow = document.getElementById(rowId);
    if (!expandRow) return;
    
    const cardHtml = expandRow.querySelector('.expanded-card').innerHTML;
    
    const printWindow = window.open('', '_blank', 'width=900,height=700');
    printWindow.document.write(`
        <html>
        <head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo reservaFaviconLinks('../'); ?>
            <title>Receipt - Reservation RES-${String(r.id).padStart(6, '0')}</title>
            <style>
                body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; padding: 40px; color: #333; }
                .ec-grid { display: grid; grid-template-columns: 2fr 1.2fr 1fr; gap: 32px; }
                .ec-section-title { font-size: 12px; text-transform: uppercase; color: #64748B; font-weight: 700; letter-spacing: 0.5px; margin-bottom: 12px; border-bottom: 1px solid #E2E8F0; padding-bottom: 8px; }
                .dl-grid { display: grid; grid-template-columns: 120px 1fr; gap: 8px 16px; margin-bottom: 16px; }
                .dl-grid dt { font-size: 13px; color: #64748B; font-weight: 500; margin: 0; }
                .dl-grid dd { font-size: 13px; color: #0F172A; font-weight: 600; margin: 0; }
                .receipt-table { width: 100%; font-size: 13px; border-collapse: collapse; }
                .receipt-table td { padding: 8px 0; border-bottom: 1px dashed #E2E8F0; }
                .receipt-table tr:last-child td { border-bottom: none; }
                .receipt-table .rt-amount { text-align: right; font-weight: 600; }
                .receipt-table .rt-total { font-size: 15px; font-weight: 700; border-top: 2px solid #CBD5E1; padding-top: 12px; margin-top: 6px; }
                .timeline-list { position: relative; padding-left: 20px; }
                .timeline-list::before { content: ''; position: absolute; left: 4px; top: 4px; bottom: 4px; width: 2px; background: #E2E8F0; }
                .tl-entry { position: relative; margin-bottom: 16px; }
                .tl-dot { position: absolute; left: -20px; top: 4px; width: 10px; height: 10px; border-radius: 50%; background: #D4AF37; border: 2px solid #FFF; }
                .tl-title { font-size: 13px; font-weight: 600; color: #0F172A; }
                .tl-time { font-size: 12px; color: #64748B; }
                .header { margin-bottom: 40px; border-bottom: 2px solid #0F172A; padding-bottom: 16px; display: flex; justify-content: space-between; align-items: flex-end; }
                .header h1 { margin: 0 0 4px 0; font-size: 28px; color: #0F172A; font-family: 'Georgia', serif; }
                .header p { margin: 0; color: #64748B; font-size: 14px; font-weight: 500; }
                .header-right { text-align: right; font-size: 13px; color: #64748B; }
            </style>
        </head>
        <body>
            <div class="header">
                <div>
                    <h1>RESERVA</h1>
                    <p>Official Reservation Receipt</p>
                </div>
                <div class="header-right">
                    <strong>ID: RES-${String(r.id).padStart(6, '0')}</strong><br>
                    Printed on: ${new Date().toLocaleDateString()}
                </div>
            </div>
            ${cardHtml}
            <script>
                window.onload = function() { setTimeout(() => { window.print(); window.close(); }, 250); }
            <\/script>
        </body>
        </html>
    `);
    printWindow.document.close();
}

function renderPagination(page, totalPages, totalRows) {
    const summary = document.getElementById('tableSummary');
    if (totalRows === 0) {
        summary.innerText = 'Showing 0 of 0 reservations';
    } else {
        const start = (page - 1) * 10 + 1;
        const end = Math.min(page * 10, totalRows);
        summary.innerText = `Showing ${start} to ${end} of ${totalRows} reservations`;
    }
    
    let html = `<button type="button" class="btn-table-primary" style="padding:4px 9px;" ${page <= 1 ? 'disabled' : ''} onclick="changePage(${page - 1})">&lt;</button>`;
    for (let i = 1; i <= totalPages; i++) {
        if (i === 1 || i === totalPages || (i >= page - 1 && i <= page + 1)) {
            const activeStyle = (i === page) ? 'background:#1e1b2e; color:#FFFFFF; border-color:#1e1b2e;' : '';
            html += `<button type="button" class="btn-table-primary" style="padding:4px 9px; ${activeStyle}" onclick="changePage(${i})">${i}</button>`;
        } else if (i === page - 2 || i === page + 2) {
            html += `<span style="padding:4px 6px; font-size:12px; color:var(--pms-text-muted);">...</span>`;
        }
    }
    html += `<button type="button" class="btn-table-primary" style="padding:4px 9px;" ${page >= totalPages || totalPages === 0 ? 'disabled' : ''} onclick="changePage(${page + 1})">&gt;</button>`;
    document.getElementById('tablePagination').innerHTML = html;
}

function changePage(p) {
    state.page = p;
    fetchData();
}

function toggleExpand(id, e) {
    if (e) {
        if (e.target.closest('button') || e.target.closest('a')) return;
        e.stopPropagation();
    }
    const el = document.getElementById(`expand_${id}`);
    if (el) {
        document.querySelectorAll('.expanded-row.show').forEach(ex => {
            if (ex !== el) ex.classList.remove('show');
        });
        el.classList.toggle('show');
    }
}

function toggleMenu(e, id) {
    e.stopPropagation();
    const menu = document.getElementById(`menu_${id}`);
    const isShowing = menu.classList.contains('show');
    closeAllMenus();
    if (!isShowing) menu.classList.add('show');
}

function closeAllMenus() {
    document.querySelectorAll('.overflow-dropdown-menu.show').forEach(m => m.classList.remove('show'));
}

document.addEventListener('click', () => {
    closeAllMenus();
});

// Action Modal Logic
const amModal = document.getElementById('actionModal');
let checkInPending = false;
function promptAction(e, id, action) {
    e.stopPropagation();
    if (checkInPending) return;
    closeAllMenus();
    const feedback = document.getElementById('amActionFeedback');
    feedback.hidden = true;
    feedback.textContent = '';
    
    const r = currentData.find(d => d.id == id);
    if (!r) return;
    
    document.getElementById('amId').value = id;
    document.getElementById('amAction').value = action;
    document.getElementById('amGuest').textContent = r.guest;
    document.getElementById('amRoom').textContent = `Room ${r.room_number}`;
    document.getElementById('amBalance').textContent = '₱' + parseFloat(r.balance).toLocaleString('en-US', {minimumFractionDigits: 2});
    
    const icon = document.getElementById('actionModalIcon');
    const svg = document.getElementById('actionModalSvg');
    const title = document.getElementById('actionModalTitle');
    const desc = document.getElementById('actionModalDesc');
    const btn = document.getElementById('amConfirmBtn');
    btn.disabled = false;
    const reasonWrap = document.getElementById('amCancelReasonWrapper');
    
    reasonWrap.style.display = 'none';
    icon.className = 'modal-icon-circle';
    
    if (action === 'checkin') {
        icon.classList.add('blue');
        svg.innerHTML = '<path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4M10 17l5-5-5-5M15 12H3"/>';
        title.textContent = 'Check In Guest?';
        desc.textContent = 'This will mark the reservation as checked in and occupy the room.';
        btn.textContent = 'Complete Check In';
    } else if (action === 'checkout') {
        icon.classList.add('green');
        svg.innerHTML = '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/>';
        title.textContent = 'Check Out Guest?';
        desc.innerHTML = r.balance > 0 ? `<strong style="color:var(--color-dirty);">Warning: Outstanding balance of ₱${parseFloat(r.balance).toLocaleString('en-US', {minimumFractionDigits: 2})}.</strong> Check out anyway?` : 'This will complete the reservation and flag the room as used for housekeeping turnover.';
        btn.textContent = 'Complete Check Out';
        if (r.amenity_checkout_blocked) {
            desc.innerHTML = `Resolve pending paid extras and settle the remaining balance before checkout. <a href="amenities.php?reservation_id=${r.id}">Open Paid Amenities</a>`;
            btn.disabled = true;
        }
    } else if (action === 'cancel') {
        icon.classList.add('red');
        svg.innerHTML = '<line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>';
        title.textContent = 'Cancel Reservation?';
        desc.textContent = 'This will cancel the booking and release the room back to available inventory.';
        btn.textContent = 'Cancel Booking';
        reasonWrap.style.display = 'block';
    } else if (action === 'refund') {
        icon.classList.add('red');
        svg.innerHTML = '<path d="M7 21V4h6a5 5 0 0 1 0 10H7"/><line x1="4" y1="7" x2="17" y2="7"/><line x1="4" y1="11" x2="17" y2="11"/>';
        title.textContent = 'Issue Refund?';
        desc.textContent = `Are you sure you want to refund ₱${parseFloat(r.amount_paid).toLocaleString('en-US', {minimumFractionDigits: 2})}?`;
        btn.textContent = 'Process Refund';
    } else if (action === 'confirm' || action === 'verify_payment') {
        icon.classList.add('green');
        svg.innerHTML = '<polyline points="20 6 9 17 4 12"/>';
        title.textContent = 'Confirm Booking?';
        desc.textContent = 'This will mark the reservation as confirmed and secure the room inventory.';
        btn.textContent = 'Confirm Booking';
    }
    
    amModal.classList.add('show');
}

function closeActionModal() {
    if (checkInPending) return;
    amModal.classList.remove('show');
}

document.getElementById('executeActionForm').addEventListener('submit', async event => {
    const form = event.currentTarget;
    if (document.getElementById('amAction').value !== 'checkin') return;
    event.preventDefault();
    if (checkInPending) return;
    checkInPending = true;
    const button = document.getElementById('amConfirmBtn');
    const feedback = document.getElementById('amActionFeedback');
    feedback.hidden = true;
    button.disabled = true;
    button.textContent = 'Checking in…';
    form.setAttribute('aria-busy', 'true');
    let completed = false;
    try {
        const response = await fetch('reservations.php', {
            method: 'POST', headers: { 'Accept': 'application/json' }, body: new FormData(form)
        });
        if (response.redirected) throw new Error('Your session may have expired. Sign in again before checking in the guest.');
        let result;
        try { result = await response.json(); }
        catch (_) { throw new Error('The server could not confirm check-in. Refresh the reservations list before trying again.'); }
        if (!response.ok || result.success !== true) throw new Error(result.message || 'Check-in could not be completed. Refresh the reservation and try again.');
        completed = true;
        checkInPending = false;
        fetchData();
        if (window.ReservaAdmin?.notify) {
            closeActionModal();
            window.ReservaAdmin.notify(result.message);
        } else {
            feedback.textContent = result.message;
            feedback.setAttribute('role', 'status');
            feedback.classList.remove('admin-alert-error');
            feedback.hidden = false;
        }
    } catch (error) {
        feedback.textContent = error instanceof TypeError
            ? 'The connection was interrupted. Refresh the reservations list to check whether check-in completed before trying again.'
            : error.message;
        feedback.setAttribute('role', 'alert');
        feedback.classList.add('admin-alert-error');
        feedback.hidden = false;
        feedback.focus();
    } finally {
        checkInPending = false;
        form.setAttribute('aria-busy', 'false');
        button.disabled = completed;
        button.textContent = completed ? 'Checked In' : 'Complete Check In';
    }
});

function escapeHtml(str) {
    if (!str) return '';
    return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

// Initial Load
fetchData();
</script>
<script src="../assets/js/theme.js?v=<?= time() ?>"></script>
</body>
</html>
