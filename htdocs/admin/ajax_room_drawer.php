<?php
require_once __DIR__.'/../includes/stays.php';
require_once '../config/db.php';
require_once '../includes/auth.php';
requireLogin(); requireAdmin();
require_once __DIR__.'/../includes/admin_operations.php';

$room_id = isset($_GET['room_id']) ? (int)$_GET['room_id'] : 0;
if (!$room_id) { 
    echo "<div style='padding:20px; color:#EF4444; font-family:Inter,sans-serif;'>Invalid room ID.</div>"; 
    exit; 
}

$today = date('Y-m-d');

// 1. Room Details & Assigned Housekeeper
$stmtRoom = $pdo->prepare("
    SELECT rm.*, u_hk.name as assigned_housekeeper_name
    FROM reserva_rooms rm
    LEFT JOIN reserva_users u_hk ON rm.assigned_housekeeper_id = u_hk.id
    WHERE rm.id = ?
");
$stmtRoom->execute([$room_id]);
$room = $stmtRoom->fetch(PDO::FETCH_ASSOC);

if (!$room) { 
    echo "<div style='padding:20px; color:#EF4444;'>Room not found.</div>"; 
    exit; 
}

$snapshot=adminRoomSnapshot($pdo,[$room]); $roomState=$snapshot['states'][$room_id];
$stayRes=$roomState['reservation']??$roomState['next'];
$stayCategory=$roomState['occupied']?'Current Guest':($stayRes?'Upcoming Guest':'No Stays Recorded');
$hkStatus=$room['housekeeping_status']; $rStatus=$room['status'];
$operationalStatus=['vacant'=>'Available now','occupied'=>'Occupied','reserved'=>'Reserved now','used'=>'Turnover needed','cleaning'=>'Cleaning','maintenance'=>'Maintenance'][$roomState['state']];
$statusBadgeClass='badge-'.(['maintenance'=>'maint','reserved'=>'reserved','cleaning'=>'cleaning','used'=>'used','occupied'=>'occupied','vacant'=>'vacant'][$roomState['state']]);

// Turnover / Checkout Date for Used / Needs Cleaning Rooms
$turnoverCheckout = null;
if ($hkStatus === 'used' || $hkStatus === 'dirty') {
    $stmtTurnover = $pdo->prepare("
        SELECT check_out FROM reserva_reservations 
        WHERE room_id = ? AND status IN ('completed', 'checked_in') 
        ORDER BY check_out DESC LIMIT 1
    ");
    $stmtTurnover->execute([$room_id]);
    $turnoverCheckout = $stmtTurnover->fetchColumn();
}

// 3. Chronological Activity Timeline (Capped to 6 events)
$timeline = $pdo->query("
    (SELECT 'housekeeping' as type, updated_at as date, CONCAT('Housekeeping: marked ', status) as text, updated_by as ref_id FROM reserva_housekeeping WHERE room_id = $room_id ORDER BY updated_at DESC LIMIT 6)
    UNION
    (SELECT 'reservation' as type, created_at as date, CONCAT('Booking #', LPAD(id, 6, '0'), ' created (', status, ')') as text, id as ref_id FROM reserva_reservations WHERE room_id = $room_id ORDER BY created_at DESC LIMIT 6)
    UNION
    (SELECT 'payment' as type, payment_date as date, CONCAT('Payment ₱', FORMAT(amount, 2), ' received') as text, reservation_id as ref_id FROM reserva_payments p JOIN reserva_reservations r ON p.reservation_id=r.id WHERE r.room_id = $room_id AND p.status='paid' ORDER BY payment_date DESC LIMIT 6)
    ORDER BY date DESC LIMIT 6
")->fetchAll(PDO::FETCH_ASSOC);
?>

<style>
    /* Drawer Internal Layout */
    .rd-wrapper {
        display: flex;
        flex-direction: column;
        height: 100%;
        background: #FFFFFF;
        font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
    }

    /* Sticky Contextual Header */
    .rd-header {
        padding: 18px 24px;
        border-bottom: 1px solid var(--pms-border, #E2E8F0);
        background: #FFFFFF;
        position: sticky;
        top: 0;
        z-index: 20;
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 16px;
        flex-wrap: wrap;
    }

    .rd-room-num {
        font-size: 22px;
        font-weight: 800;
        color: var(--text-primary, #0F172A);
        margin: 0;
        display: flex;
        align-items: center;
        gap: 10px;
    }

    .rd-meta-line {
        font-size: 13px;
        color: var(--text-muted, #64748B);
        margin-top: 3px;
        display: flex;
        align-items: center;
        gap: 6px;
    }

    .rd-header-actions {
        display: flex;
        align-items: center;
        gap: 10px;
    }

    /* Badges - matching card badge styling and colors exactly */
    .rd-badge {
        padding: 3px 9px;
        border-radius: 6px;
        font-size: 11px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.4px;
        display: inline-flex;
        align-items: center;
        gap: 5px;
    }
    .badge-vacant { background: rgba(5, 150, 105, 0.1); color: #059669; border: 1px solid rgba(5, 150, 105, 0.2); }
    .badge-occupied { background: rgba(37, 99, 235, 0.1); color: #2563EB; border: 1px solid rgba(37, 99, 235, 0.2); }
    .badge-reserved { background: rgba(217, 119, 6, 0.1); color: #D97706; border: 1px solid rgba(217, 119, 6, 0.2); }
    .badge-used,
    .badge-dirty { background: rgba(220, 38, 38, 0.1); color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.2); }
    .badge-cleaning { background: rgba(202, 138, 4, 0.1); color: #CA8A04; border: 1px solid rgba(202, 138, 4, 0.2); }
    .badge-maint { background: rgba(124, 58, 237, 0.1); color: #7C3AED; border: 1px solid rgba(124, 58, 237, 0.2); }

    /* Action Buttons */
    .btn-rd-primary {
        background: #1e1b2e;
        color: #FFFFFF;
        border: none;
        padding: 8px 16px;
        border-radius: 8px;
        font-size: 13px;
        font-weight: 600;
        text-decoration: none;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        gap: 6px;
        transition: all 0.15s ease;
    }
    .btn-rd-primary:hover {
        background: #c8a951;
        color: #1e1b2e;
    }

    .btn-rd-secondary {
        background: var(--pms-card, #F8FAFC);
        color: var(--text-primary, #0F172A);
        border: 1px solid var(--pms-border, #E2E8F0);
        padding: 8px 14px;
        border-radius: 8px;
        font-size: 13px;
        font-weight: 600;
        text-decoration: none;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        gap: 5px;
        transition: all 0.15s ease;
    }
    .btn-rd-secondary:hover {
        border-color: #c8a951;
        color: #c8a951;
    }

    .rd-btn-close {
        background: transparent;
        border: 1px solid var(--pms-border, #E2E8F0);
        border-radius: 8px;
        width: 34px;
        height: 34px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 18px;
        color: var(--text-muted, #64748B);
        cursor: pointer;
        transition: all 0.15s ease;
    }
    .rd-btn-close:hover {
        color: #DC2626;
        border-color: #DC2626;
        background: rgba(220, 38, 38, 0.05);
    }

    /* Split Grid */
    .rd-body-grid {
        display: grid;
        grid-template-columns: 1fr 340px;
        gap: 24px;
        padding: 24px;
        align-items: start;
    }

    @media (max-width: 1024px) {
        .rd-body-grid {
            grid-template-columns: 1fr;
        }
    }

    /* Cards */
    .rd-card {
        background: #FFFFFF;
        border: 1px solid var(--pms-border, #E2E8F0);
        border-radius: 12px;
        padding: 16px;
        margin-bottom: 16px;
        box-shadow: 0 1px 3px rgba(0, 0, 0, 0.02);
    }

    .rd-card-title {
        font-size: 11px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        color: var(--text-muted, #64748B);
        margin-bottom: 12px;
        display: flex;
        align-items: center;
        justify-content: space-between;
    }

    .rd-info-row {
        display: flex;
        justify-content: space-between;
        align-items: center;
        padding: 8px 0;
        border-bottom: 1px solid rgba(0, 0, 0, 0.04);
        font-size: 13px;
    }
    .rd-info-row:last-child {
        border-bottom: none;
    }
    .rd-info-lbl {
        color: var(--text-muted, #64748B);
    }
    .rd-info-val {
        font-weight: 600;
        color: var(--text-primary, #0F172A);
        text-align: right;
    }

    /* Timeline */
    .tl-list {
        position: relative;
        padding-left: 18px;
        margin-top: 6px;
    }
    .tl-list::before {
        content: '';
        position: absolute;
        left: 5px;
        top: 4px;
        bottom: 4px;
        width: 2px;
        background: #E2E8F0;
    }
    .tl-entry {
        position: relative;
        margin-bottom: 14px;
    }
    .tl-entry:last-child {
        margin-bottom: 0;
    }
    .tl-bullet {
        position: absolute;
        left: -18px;
        top: 3px;
        width: 8px;
        height: 8px;
        border-radius: 50%;
        background: #c8a951;
        border: 2px solid #FFFFFF;
    }
    .tl-bullet.housekeeping { background: #CA8A04; }
    .tl-bullet.payment { background: #059669; }
    .tl-bullet.reservation { background: #2563EB; }
    .tl-time {
        font-size: 10px;
        color: var(--text-muted, #64748B);
    }
    .tl-desc {
        font-size: 12px;
        font-weight: 500;
        color: var(--text-primary, #0F172A);
        margin-top: 1px;
    }

    /* Independent desktop panes; touch devices retain one natural vertical flow. */
    .rd-wrapper { height: auto; min-height: 100%; }
    .rd-header { flex-shrink: 0; }
    .rd-meta-line { flex-wrap: wrap; }
    .rd-body-grid { grid-template-columns: minmax(0, 1fr) 340px; }
    .rd-left-col, .rd-right-col { min-width: 0; }
    .rd-calendar-frame { display: block; width: 100%; height: 520px; border: 0; border-radius: 12px; background: transparent; }
    .rd-info-row { gap: 12px; }
    .rd-info-val { overflow-wrap: anywhere; }
    @media (max-width: 1024px), (pointer: coarse) {
        .rd-body-grid { grid-template-columns: minmax(0,1fr); }
    }
    @media (min-width: 1200px) and (hover: hover) and (pointer: fine) {
        #roomDrawer:has(.rd-wrapper) { overflow: hidden; }
        #roomDrawer .rd-wrapper { height: 100%; min-height: 0; flex: 1; overflow: hidden; }
        #roomDrawer .rd-body-grid { flex: 1; min-height: 0; overflow: hidden; align-items: stretch; }
        #roomDrawer .rd-left-col, #roomDrawer .rd-right-col { overflow-y: auto; min-height: 0; overscroll-behavior: contain; scrollbar-gutter: stable; }
        #roomDrawer .rd-right-col { padding-right: 6px; }
    }
    [data-theme="dark"] .rd-wrapper, [data-theme="dark"] .rd-header, [data-theme="dark"] .rd-card { background: #1e293b; color: #f1f5f9; }
    [data-theme="dark"] .rd-wrapper { --text-primary: #f1f5f9; --text-muted: #a8b6ca; --pms-border: #334155; }
    [data-theme="dark"] .rd-info-row { border-color: #334155; }
    @media (max-width: 600px) {
        .rd-header, .rd-body-grid { padding: 16px; }
        .rd-room-num { font-size: 20px; flex-wrap: wrap; }
        .rd-header-actions { flex-wrap: wrap; }
        .rd-info-lbl { flex-shrink: 0; }
    }
</style>

<div class="rd-wrapper">

    <!-- Sticky Contextual Header -->
    <header class="rd-header">
        <div>
            <h2 class="rd-room-num">
                <span>Room <?= htmlspecialchars($room['room_number']) ?></span>
                <span class="rd-badge <?= $statusBadgeClass ?>"><?= $operationalStatus ?></span>
            </h2>
            <div class="rd-meta-line">
                <span><?= htmlspecialchars($room['room_type']) ?></span>
                <span>•</span>
                <span><?= htmlspecialchars($room['floor']) ?></span>
                <span>•</span>
                <span>Capacity: <?= $room['capacity'] ?> Guests</span>
                <span>•</span>
                <span>₱<?= number_format($room['price_per_night'], 2) ?> / night</span>
            </div>
        </div>

        <div class="rd-header-actions">
            <?php if ($roomState['state'] === 'used'): ?>
                <a href="housekeeping.php?search=<?= urlencode($room['room_number']) ?>" class="btn-rd-primary" onclick="if(typeof openAssignModal==='function'){event.preventDefault(); closeDrawer(); openAssignModal(<?= $room['id'] ?>, '<?= htmlspecialchars($room['room_number'], ENT_QUOTES) ?>', <?= (int)($room['assigned_housekeeper_id'] ?? 0) ?>);}" target="_top">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M2 4v16"/><path d="M2 8h18a2 2 0 0 1 2 2v10"/><path d="M2 17h20"/><path d="M6 8v9"/></svg>
                    <span>Assign Housekeeper</span>
                </a>
            <?php elseif ($stayCategory === 'Current Guest'): ?>
                <a href="reservations.php?search=<?= urlencode($stayRes['id']) ?>" class="btn-rd-primary" target="_top">
                    <span>View Reservation</span>
                </a>
            <?php elseif ($stayCategory === 'Upcoming Guest' && $stayRes['check_in'] === $today): ?>
                <a href="reservations.php?search=<?= urlencode($stayRes['id']) ?>" class="btn-rd-primary" target="_top">
                    <span><?= $stayRes['status']==='pending'?'Review Reservation Hold':'View Arrival' ?></span>
                </a>
            <?php elseif ($roomState['state'] === 'vacant'): ?>
                <a href="walkin.php?room=<?= $room['id'] ?>" class="btn-rd-primary" target="_top">
                    <span>+ Create Reservation</span>
                </a>
            <?php endif; ?>

            <a href="rooms.php?search=<?= urlencode($room['room_number']) ?>" class="btn-rd-secondary" target="_top" title="Room Settings">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
            </a>

            <button type="button" class="rd-btn-close" onclick="closeDrawer()" title="Close Details" aria-label="Close room details">&times;</button>
        </div>
    </header>

    <!-- Two-Column Body -->
    <div class="rd-body-grid">
        
        <!-- LEFT: Calendar Area -->
        <div class="rd-left-col">
            <div style="font-size:12px; font-weight:700; text-transform:uppercase; letter-spacing:0.5px; color:var(--text-muted,#64748B); margin-bottom:10px;">
                Availability & Reservations Calendar
            </div>
            <iframe src="ajax_get_room_calendar.php?room_id=<?= $room_id ?>"
                    class="rd-calendar-frame" title="Room availability and reservations calendar">
            </iframe>
        </div>

        <!-- RIGHT: Contextual Operational Sidebar -->
        <div class="rd-right-col">
            
            <!-- 1. Room Information -->
            <div class="rd-card">
                <div class="rd-card-title">Room Information</div>
                <div class="rd-info-row">
                    <span class="rd-info-lbl">Room Type</span>
                    <span class="rd-info-val"><?= htmlspecialchars($room['room_type']) ?></span>
                </div>
                <div class="rd-info-row">
                    <span class="rd-info-lbl">Floor Location</span>
                    <span class="rd-info-val"><?= htmlspecialchars($room['floor']) ?></span>
                </div>
                <div class="rd-info-row">
                    <span class="rd-info-lbl">Standard Capacity</span>
                    <span class="rd-info-val"><?= $room['capacity'] ?> Guests</span>
                </div>
                <div class="rd-info-row">
                    <span class="rd-info-lbl">Operational Status</span>
                    <span class="rd-badge <?= $statusBadgeClass ?>" style="font-size:10px;"><?= $operationalStatus ?></span>
                </div>
            </div>

            <!-- 2. Dynamic Stay Info (Current / Upcoming / Last Stay) -->
            <div class="rd-card">
                <div class="rd-card-title">
                    <span><?= $stayCategory ?></span>
                    <?php if ($stayRes): ?>
                        <span style="font-size:10px; font-weight:600; color:var(--text-muted);">#<?= str_pad($stayRes['id'], 6, '0', STR_PAD_LEFT) ?></span>
                    <?php endif; ?>
                </div>

                <?php if ($stayRes): 
                    $tot = $stayRes['total_amount'] ?? 0;
                    $pd = $stayRes['total_paid'] ?? 0;
                    $isPaid = ($tot > 0 && $pd >= $tot);
                ?>
                    <div class="rd-info-row">
                        <span class="rd-info-lbl">Guest Name</span>
                        <span class="rd-info-val">👤 <?= htmlspecialchars($stayRes['guest_name']) ?></span>
                    </div>
                    <?php if ($stayRes['email'] || $stayRes['phone']): ?>
                    <div class="rd-info-row">
                        <span class="rd-info-lbl">Contact</span>
                        <span class="rd-info-val" style="font-weight:400; font-size:12px; color:var(--text-muted);">
                            <?= htmlspecialchars($stayRes['phone'] ?: $stayRes['email']) ?>
                        </span>
                    </div>
                    <?php endif; ?>
                    <div class="rd-info-row">
                        <span class="rd-info-lbl">Stay Duration</span>
                        <span class="rd-info-val"><?= htmlspecialchars(stayDate($stayRes)) ?> – <?= htmlspecialchars(stayDate($stayRes,true)) ?></span>
                    </div>
                    <div class="rd-info-row">
                        <span class="rd-info-lbl">Duration</span>
                        <span class="rd-info-val"><?= htmlspecialchars(stayLabel($stayRes)) ?></span>
                    </div>
                    <div class="rd-info-row">
                        <span class="rd-info-lbl">Payment</span>
                        <span class="rd-info-val" style="<?= $isPaid ? 'color:#059669;' : 'color:#DC2626;' ?>">
                            ₱<?= number_format($tot, 2) ?> (<?= $isPaid ? 'Paid' : 'Unpaid' ?>)
                        </span>
                    </div>
                    <div style="margin-top:12px; padding-top:10px; border-top:1px solid rgba(0,0,0,0.05); text-align:right;">
                        <a href="reservations.php?search=<?= urlencode($stayRes['id']) ?>" class="btn-rd-secondary" style="font-size:11px; padding:4px 10px;" target="_top">
                            <span>View Reservation Details &rarr;</span>
                        </a>
                    </div>
                <?php else: ?>
                    <div style="padding:10px 0; color:var(--text-muted); font-size:12px; font-style:italic;">
                        No current or upcoming reservations assigned to this room.
                    </div>
                <?php endif; ?>
            </div>

            <!-- 3. Housekeeping Status & Turnover Action -->
            <div class="rd-card">
                <div class="rd-card-title">
                    <span>Housekeeping & Turnover</span>
                </div>
                <div class="rd-info-row">
                    <span class="rd-info-lbl">Current State</span>
                    <span class="rd-info-val" style="<?= ($hkStatus === 'used' || $hkStatus === 'dirty') ? 'color:#DC2626;' : ($hkStatus === 'in_progress' ? 'color:#CA8A04;' : 'color:#059669;') ?>">
                        <?= ($hkStatus === 'used' || $hkStatus === 'dirty') ? 'Used' : ucfirst(str_replace('_', ' ', $hkStatus)) ?>
                    </span>
                </div>
                <?php if (($hkStatus === 'used' || $hkStatus === 'dirty') && $turnoverCheckout): 
                    $tDays = (int)((strtotime($today) - strtotime($turnoverCheckout)) / 86400);
                ?>
                    <div class="rd-info-row">
                        <span class="rd-info-lbl">Turnover Due Since</span>
                        <span class="rd-info-val" style="color:#DC2626; font-weight:700;">
                            <?= date('M d, Y', strtotime($turnoverCheckout)) ?>
                            <?php if ($tDays > 0): ?>
                                (<?= $tDays ?>d overdue)
                            <?php elseif ($tDays === 0): ?>
                                (Today)
                            <?php endif; ?>
                        </span>
                    </div>
                <?php endif; ?>
                <div class="rd-info-row">
                    <span class="rd-info-lbl">Assigned Staff</span>
                    <span class="rd-info-val">
                        <?= htmlspecialchars($room['assigned_housekeeper_name'] ?: 'Unassigned') ?>
                    </span>
                </div>
                <?php if ($hkStatus === 'used' || $hkStatus === 'dirty'): ?>
                    <div style="margin-top:12px; padding-top:10px; border-top:1px solid rgba(0,0,0,0.05);">
                        <a href="housekeeping.php?search=<?= urlencode($room['room_number']) ?>" class="btn-rd-primary" style="width:100%; justify-content:center;" onclick="if(typeof openAssignModal==='function'){event.preventDefault(); closeDrawer(); openAssignModal(<?= $room['id'] ?>, '<?= htmlspecialchars($room['room_number'], ENT_QUOTES) ?>', <?= (int)($room['assigned_housekeeper_id'] ?? 0) ?>);}" target="_top">
                            <span>Assign Housekeeper &rarr;</span>
                        </a>
                    </div>
                <?php endif; ?>
            </div>

            <!-- 4. Recent Activity Timeline (Capped with View Full Activity) -->
            <div class="rd-card">
                <div class="rd-card-title">Recent Activity</div>
                <?php if (!empty($timeline)): ?>
                    <div class="tl-list">
                        <?php foreach ($timeline as $item): ?>
                            <div class="tl-entry">
                                <div class="tl-bullet <?= $item['type'] ?>"></div>
                                <div class="tl-time"><?= date('M d, g:i A', strtotime($item['date'])) ?></div>
                                <div class="tl-desc"><?= htmlspecialchars($item['text']) ?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div style="margin-top:12px; padding-top:10px; border-top:1px solid rgba(0,0,0,0.05); text-align:right;">
                        <a href="reports.php" class="btn-rd-secondary" style="font-size:11px; padding:4px 10px;" target="_top">
                            <span>View Full Activity &rarr;</span>
                        </a>
                    </div>
                <?php else: ?>
                    <div style="color:var(--text-muted); font-size:12px; font-style:italic;">No recent activity logs.</div>
                <?php endif; ?>
            </div>

        </div>

    </div>

</div>

<script>
// Update modal title if needed
if (document.getElementById('drawerTitle')) {
    document.getElementById('drawerTitle').innerText = 'Room <?= htmlspecialchars($room['room_number']) ?> Details';
}
</script>
