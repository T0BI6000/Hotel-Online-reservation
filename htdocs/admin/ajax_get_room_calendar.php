<?php
require_once __DIR__.'/../includes/stays.php';
require_once '../config/db.php';
require_once '../includes/auth.php';
requireLogin(); requireAdmin();

$room_id = isset($_GET['room_id']) ? (int)$_GET['room_id'] : 0;
$view = isset($_GET['v']) && in_array($_GET['v'], ['month', '14days', 'week']) ? $_GET['v'] : 'month';
$year = isset($_GET['y']) ? (int)$_GET['y'] : (int)date('Y');
$month = isset($_GET['m']) ? (int)$_GET['m'] : (int)date('m');

if (!$room_id) {
    echo "<div style='padding:20px; color:#EF4444; font-family:Inter,sans-serif;'>Invalid room ID.</div>";
    exit;
}

if ($month < 1) { $month = 12; $year--; }
if ($month > 12) { $month = 1; $year++; }

$today = date('Y-m-d');
$monthStr = str_pad($month, 2, '0', STR_PAD_LEFT);

// Calculate date bounds based on view
if ($view === '14days') {
    $refDate = isset($_GET['d']) ? $_GET['d'] : $today;
    $startDate = date('Y-m-d', strtotime('-2 days', strtotime($refDate)));
    $endDate = date('Y-m-d', strtotime('+13 days', strtotime($startDate)));
} elseif ($view === 'week') {
    $refDate = isset($_GET['d']) ? $_GET['d'] : $today;
    $dayOfWeek = (int)date('w', strtotime($refDate));
    $startOffset = ($dayOfWeek == 0) ? -6 : 1 - $dayOfWeek; // Monday
    $startDate = date('Y-m-d', strtotime("$startOffset days", strtotime($refDate)));
    $endDate = date('Y-m-d', strtotime('+6 days', strtotime($startDate)));
} else {
    $startDate = "$year-$monthStr-01";
    $daysInMonth = (int)date('t', strtotime($startDate));
    $endDate = "$year-$monthStr-$daysInMonth";
    $firstDayOfWeek = date('w', strtotime($startDate));
}

// 1. Room Details
$stmtRoom = $pdo->prepare("SELECT * FROM reserva_rooms WHERE id = ?");
$stmtRoom->execute([$room_id]);
$room = $stmtRoom->fetch(PDO::FETCH_ASSOC);

if (!$room) {
    echo "<div style='padding:20px; color:#EF4444;'>Room not found.</div>";
    exit;
}

// 2. Fetch Overlapping Reservations for Date Range
$stmt = $pdo->prepare("
    SELECT r.*, u.name as guest, u.email, u.phone,
        DATEDIFF(r.check_out, r.check_in) as nights_count,
        (SELECT COALESCE(SUM(amount), 0) FROM reserva_payments WHERE reservation_id = r.id AND status = 'paid') as total_paid
    FROM reserva_reservations r
    JOIN reserva_users u ON r.user_id = u.id
    WHERE r.status IN ('confirmed', 'pending', 'checked_in', 'completed')
    AND r.room_id = ?
    AND r.check_in <= ? AND (r.check_out >= ? OR r.status='checked_in') AND COALESCE(r.needs_review,0)=0 AND (r.status<>'pending' OR r.hold_expires_at>NOW() OR EXISTS(SELECT 1 FROM reserva_payments p WHERE p.reservation_id=r.id AND p.status='paid'))
    ORDER BY r.check_in ASC
");
$stmt->execute([$room_id, $endDate, $startDate]);
$reservations = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Map availability by Date with range position
$dateMap = [];
foreach ($reservations as $res) {
    $cIn = $res['check_in'];
    $cOut = $res['status']==='checked_in'?max($res['check_out'],$today):$res['check_out'];
    
    $current = strtotime(max($startDate, $cIn));
    $endBooking = strtotime(min($endDate, $cOut));
    
    while ($current <= $endBooking) {
        $d = date('Y-m-d', $current);
        if (!isset($dateMap[$d])) $dateMap[$d] = [];
        
        $isStart = ($d === $cIn);
        $isEnd = ($d === $cOut);
        $isSingle = ($cIn === $cOut);
        
        $pos = 'range-mid';
        if ($isSingle) $pos = 'range-single';
        elseif ($isStart) $pos = 'range-start';
        elseif ($isEnd) $pos = 'range-end';
        
        $dateMap[$d][] = array_merge($res, ['range_pos' => $pos]);
        $current = strtotime('+1 day', $current);
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo reservaFaviconLinks('../'); ?>
    <meta charset="UTF-8">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --cal-bg: #FFFFFF;
            --cal-surface: #F8FAFC;
            --cal-border: #E2E8F0;
            --cal-divider: rgba(0, 0, 0, 0.06);
            --cal-text: #1E293B;
            --cal-text-muted: #64748B;
            
            --color-occupied: #2563EB;
            --color-confirmed: #D97706;
            --color-completed: #059669;
            --color-maint: #7C3AED;
            --gold-primary: #c8a951;
        }

        body {
            background: transparent;
            margin: 0;
            padding: 0;
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            color: var(--cal-text);
            -webkit-font-smoothing: antialiased;
        }

        .cal-container {
            padding: 14px 16px;
        }

        .cal-toolbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 12px;
            gap: 10px;
            flex-wrap: wrap;
        }

        .cal-view-tabs {
            display: inline-flex;
            background: var(--cal-surface);
            border: 1px solid var(--cal-border);
            border-radius: 8px;
            padding: 2px;
            gap: 2px;
        }

        .cal-tab-btn {
            background: transparent;
            border: none;
            padding: 5px 12px;
            font-size: 12px;
            font-weight: 600;
            color: var(--cal-text-muted);
            border-radius: 6px;
            cursor: pointer;
            transition: all 0.15s ease;
            text-decoration: none;
        }

        .cal-tab-btn:hover {
            color: var(--cal-text);
        }

        .cal-tab-btn.active {
            background: #FFFFFF;
            color: var(--cal-text);
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.08);
        }

        .cal-nav-group {
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .cal-btn {
            background: var(--cal-surface);
            border: 1px solid var(--cal-border);
            border-radius: 6px;
            padding: 4px 10px;
            font-size: 12px;
            font-weight: 600;
            color: var(--cal-text);
            cursor: pointer;
            transition: all 0.15s ease;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }

        .cal-btn:hover {
            background: #FFFFFF;
            border-color: var(--gold-primary);
            color: var(--gold-primary);
        }

        .cal-period-label {
            font-size: 13px;
            font-weight: 700;
            color: var(--cal-text);
            min-width: 120px;
            text-align: center;
        }

        .cal-card {
            background: #FFFFFF;
            border: 1px solid var(--cal-border);
            border-radius: 12px;
            padding: 14px;
            box-shadow: 0 1px 4px rgba(0, 0, 0, 0.02);
        }

        .month-grid {
            display: grid;
            grid-template-columns: repeat(7, 1fr);
            row-gap: 6px;
        }

        .cal-header-cell {
            text-align: center;
            font-weight: 700;
            font-size: 11px;
            color: var(--cal-text-muted);
            padding-bottom: 8px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .cal-day-cell {
            position: relative;
            height: 36px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 13px;
            font-weight: 500;
            color: var(--cal-text);
            cursor: pointer;
            user-select: none;
        }

        .cal-day-cell.empty {
            cursor: default;
        }

        .today-pill {
            width: 28px;
            height: 28px;
            border-radius: 50%;
            border: 2px solid var(--gold-primary);
            color: var(--cal-text);
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 700;
        }

        .capsule {
            position: absolute;
            inset: 2px 0;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 600;
            font-size: 12px;
            z-index: 1;
            transition: all 0.15s ease;
        }

        .capsule.status-checked_in {
            background: var(--color-occupied);
            color: #FFFFFF;
        }
        .capsule.status-confirmed,
        .capsule.status-pending {
            background: var(--color-confirmed);
            color: #FFFFFF;
        }
        .capsule.status-completed {
            background: var(--color-completed);
            color: #FFFFFF;
        }
        .capsule.status-maintenance {
            background: var(--color-maint);
            color: #FFFFFF;
        }

        .capsule.range-start {
            border-top-left-radius: 8px;
            border-bottom-left-radius: 8px;
            left: 2px;
        }
        .capsule.range-mid {
            border-radius: 0;
            left: 0;
            right: 0;
        }
        .capsule.range-end {
            border-top-right-radius: 8px;
            border-bottom-right-radius: 8px;
            right: 2px;
        }
        .capsule.range-single {
            border-radius: 8px;
            left: 2px;
            right: 2px;
        }

        .capsule:hover {
            filter: brightness(1.1);
            transform: scale(1.04);
            z-index: 10;
        }

        .timeline-14-grid {
            display: grid;
            grid-template-columns: repeat(14, 1fr);
            gap: 4px;
            overflow-x: auto;
            padding-bottom: 6px;
        }

        .t14-col {
            display: flex;
            flex-direction: column;
            align-items: center;
            background: var(--cal-surface);
            border: 1px solid var(--cal-border);
            border-radius: 8px;
            padding: 6px 3px;
            min-width: 42px;
            transition: all 0.15s ease;
        }

        .t14-col.is-today {
            border-color: var(--gold-primary);
            background: rgba(200, 169, 81, 0.08);
        }

        .t14-day-name {
            font-size: 10px;
            font-weight: 700;
            color: var(--cal-text-muted);
            text-transform: uppercase;
        }

        .t14-date-num {
            font-size: 13px;
            font-weight: 700;
            color: var(--cal-text);
            margin: 2px 0 5px 0;
        }

        .t14-col.is-today .t14-date-num {
            color: var(--gold-primary);
        }

        .t14-status-box {
            width: 100%;
            height: 44px;
            border-radius: 6px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            font-size: 9px;
            font-weight: 600;
            cursor: pointer;
            transition: transform 0.15s ease;
        }

        .t14-status-box:hover {
            transform: scale(1.05);
        }

        .t14-status-box.vacant {
            background: rgba(16, 185, 129, 0.08);
            border: 1px dashed rgba(16, 185, 129, 0.4);
            color: #059669;
        }

        .t14-status-box.checked_in {
            background: var(--color-occupied);
            color: #FFFFFF;
        }

        .t14-status-box.confirmed,
        .t14-status-box.pending {
            background: var(--color-confirmed);
            color: #FFFFFF;
        }

        .t14-status-box.completed {
            background: var(--color-completed);
            color: #FFFFFF;
        }

        .t14-status-box.maintenance {
            background: var(--color-maint);
            color: #FFFFFF;
        }

        .bk-popover {
            display: none;
            position: absolute;
            top: calc(100% + 6px);
            left: 50%;
            transform: translateX(-50%);
            width: 230px;
            background: #FFFFFF;
            border: 1px solid var(--cal-border);
            border-radius: 10px;
            padding: 12px 14px;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.15);
            z-index: 100;
            color: var(--cal-text);
            text-align: left;
            cursor: default;
        }

        .cal-day-cell.show-popover .bk-popover,
        .t14-status-box.show-popover .bk-popover {
            display: block;
        }

        .pop-title {
            font-size: 13px;
            font-weight: 700;
            color: var(--cal-text);
            margin-bottom: 2px;
        }

        .pop-res-id {
            font-size: 11px;
            color: var(--cal-text-muted);
            margin-bottom: 8px;
        }

        .pop-row {
            display: flex;
            justify-content: space-between;
            font-size: 11px;
            margin-bottom: 4px;
            color: var(--cal-text-muted);
        }

        .pop-row strong {
            color: var(--cal-text);
        }

        .pop-footer {
            margin-top: 8px;
            padding-top: 8px;
            border-top: 1px solid var(--cal-divider);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .pop-link {
            font-size: 11px;
            font-weight: 600;
            color: var(--gold-primary);
            text-decoration: none;
            cursor: pointer;
        }

        .pop-link:hover {
            text-decoration: underline;
        }

        .cal-legend {
            display: flex;
            gap: 14px;
            flex-wrap: wrap;
            margin-top: 12px;
            font-size: 11px;
            font-weight: 600;
            color: var(--cal-text-muted);
            justify-content: center;
            border-top: 1px solid var(--cal-divider);
            padding-top: 10px;
        }

        .legend-item {
            display: flex;
            align-items: center;
            gap: 6px;
        }

        .legend-dot {
            width: 8px;
            height: 8px;
            border-radius: 50%;
        }
    </style>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="../assets/css/room-calendar.css?v=2">
</head>
<body>

<div class="cal-container">

    <div class="cal-toolbar">
        <div class="cal-view-tabs">
            <a href="?room_id=<?= $room_id ?>&v=month&m=<?= $month ?>&y=<?= $year ?>" class="cal-tab-btn <?= $view === 'month' ? 'active' : '' ?>">Month</a>
            <a href="?room_id=<?= $room_id ?>&v=14days" class="cal-tab-btn <?= $view === '14days' ? 'active' : '' ?>">14 Days</a>
            <a href="?room_id=<?= $room_id ?>&v=week" class="cal-tab-btn <?= $view === 'week' ? 'active' : '' ?>">Week</a>
        </div>

        <div class="cal-nav-group">
            <?php if ($view === 'month'): ?>
                <a href="?room_id=<?= $room_id ?>&v=month&m=<?= $month - 1 ?>&y=<?= $year ?>" class="cal-btn" title="Previous Month">&larr;</a>
                <span class="cal-period-label"><?= date('F Y', strtotime($startDate)) ?></span>
                <a href="?room_id=<?= $room_id ?>&v=month&m=<?= $month + 1 ?>&y=<?= $year ?>" class="cal-btn" title="Next Month">&rarr;</a>
                <a href="?room_id=<?= $room_id ?>&v=month&m=<?= date('n') ?>&y=<?= date('Y') ?>" class="cal-btn" style="font-size:11px;">Today</a>
            <?php elseif ($view === '14days'): ?>
                <span class="cal-period-label"><?= date('M d', strtotime($startDate)) ?> – <?= date('M d, Y', strtotime($endDate)) ?></span>
                <a href="?room_id=<?= $room_id ?>&v=14days" class="cal-btn" style="font-size:11px;">Current 14 Days</a>
            <?php else: ?>
                <span class="cal-period-label"><?= date('M d', strtotime($startDate)) ?> – <?= date('M d, Y', strtotime($endDate)) ?></span>
                <a href="?room_id=<?= $room_id ?>&v=week" class="cal-btn" style="font-size:11px;">This Week</a>
            <?php endif; ?>
        </div>
    </div>

    <div class="cal-card">
        
        <?php if ($view === 'month'): ?>
            <div class="month-grid">
                <div class="cal-header-cell">Sun</div>
                <div class="cal-header-cell">Mon</div>
                <div class="cal-header-cell">Tue</div>
                <div class="cal-header-cell">Wed</div>
                <div class="cal-header-cell">Thu</div>
                <div class="cal-header-cell">Fri</div>
                <div class="cal-header-cell">Sat</div>

                <?php
                for ($i = 0; $i < $firstDayOfWeek; $i++) {
                    echo '<div class="cal-day-cell empty"></div>';
                }

                for ($day = 1; $day <= $daysInMonth; $day++) {
                    $dateStr = sprintf("%04d-%02d-%02d", $year, $month, $day);
                    $isToday = ($dateStr === $today);
                    $resList = $dateMap[$dateStr] ?? [];
                    $hasRes = !empty($resList);

                    echo "<div class='cal-day-cell " . ($isToday ? 'is-today' : '') . "' data-date='$dateStr' onclick='togglePopover(this, event)'>";

                    if ($hasRes) {
                        $res = $resList[0];
                        // Join only the same visible reservation; cap each week and viewport edge.
                        $weekday = (int)date('w', strtotime($dateStr));
                        $previous = $dateMap[date('Y-m-d', strtotime($dateStr . ' -1 day'))][0] ?? null;
                        $next = $dateMap[date('Y-m-d', strtotime($dateStr . ' +1 day'))][0] ?? null;
                        $joinsPrevious = $day > 1 && $weekday !== 0 && $previous && $previous['id'] === $res['id'];
                        $joinsNext = $day < $daysInMonth && $weekday !== 6 && $next && $next['id'] === $res['id'];
                        $posClass = $joinsPrevious ? ($joinsNext ? 'range-mid' : 'range-end') : ($joinsNext ? 'range-start' : 'range-single');
                        $statusClass = 'status-' . $res['status'];
                        $isFullyPaid = ($res['total_amount'] > 0 && $res['total_paid'] >= $res['total_amount']);

                        $popover = "
                            <div class='bk-popover' onclick='event.stopPropagation()'>
                                <div class='pop-title'>" . htmlspecialchars($res['guest']) . "</div>
                                <div class='pop-res-id'>Res #" . str_pad($res['id'], 6, '0', STR_PAD_LEFT) . "</div>
                                <div class='pop-row'><span>Dates:</span> <strong>" . htmlspecialchars(stayDate($res).' → '.stayDate($res,true)) . "</strong></div>
                                <div class='pop-row'><span>Stay:</span> <strong>" . htmlspecialchars(stayLabel($res)) . "</strong></div>
                                <div class='pop-row'><span>Payment:</span> <strong>" . ($isFullyPaid ? 'Fully Paid' : 'Unpaid / Partial') . "</strong></div>
                                <div class='pop-row'><span>Status:</span> <strong>" . ucfirst(str_replace('_', ' ', $res['status'])) . "</strong></div>
                                <div class='pop-footer'>
                                    <span style='font-weight:700; font-size:12px;'>₱" . number_format($res['total_amount'], 2) . "</span>
                                    <a class='pop-link' onclick='openReservationModal(" . $res['id'] . ")'>View Details &rarr;</a>
                                </div>
                            </div>
                        ";

                        echo "<div class='capsule $posClass $statusClass'>$day $popover</div>";
                    } elseif ($isToday) {
                        echo "<div class='today-pill'>$day</div>";
                    } else {
                        echo "<span>$day</span>";
                    }

                    echo "</div>";
                }

                $totalCells = $firstDayOfWeek + $daysInMonth;
                $remaining = (7 - ($totalCells % 7)) % 7;
                for ($i = 0; $i < $remaining; $i++) {
                    echo '<div class="cal-day-cell empty"></div>';
                }
                ?>
            </div>

        <?php elseif ($view === '14days'): ?>
            <div class="timeline-14-grid">
                <?php
                $curr = strtotime($startDate);
                $endT = strtotime($endDate);
                while ($curr <= $endT):
                    $dStr = date('Y-m-d', $curr);
                    $isToday = ($dStr === $today);
                    $resList = $dateMap[$dStr] ?? [];
                    $hasRes = !empty($resList);
                ?>
                <div class="t14-col <?= $isToday ? 'is-today' : '' ?>">
                    <span class="t14-day-name"><?= date('D', $curr) ?></span>
                    <span class="t14-date-num"><?= date('j', $curr) ?></span>
                    
                    <?php if ($hasRes): foreach ($resList as $res): ?>
                        <div class="t14-status-box <?= $res['status'] ?>" onclick="togglePopover(this, event)">
                            <span style="font-size:9px;"><?= ($dStr === $res['check_in'] ? 'IN' : ($dStr === $res['check_out'] ? 'OUT' : 'STAY')) ?></span>
                            <span style="font-size:10px; font-weight:700; max-width:38px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;"><?= htmlspecialchars(explode(' ', $res['guest'])[0]) ?></span>
                            
                            <div class="bk-popover" onclick="event.stopPropagation()">
                                <div class="pop-title"><?= htmlspecialchars($res['guest']) ?></div>
                                <div class="pop-res-id">Res #<?= str_pad($res['id'], 6, '0', STR_PAD_LEFT) ?></div>
                                <div class="pop-row"><span>Dates:</span> <strong><?= htmlspecialchars(stayDate($res)) ?> – <?= htmlspecialchars(stayDate($res,true)) ?></strong></div>
                                <div class="pop-row"><span>Stay:</span> <strong><?= htmlspecialchars(stayLabel($res)) ?></strong></div>
                                <div class="pop-row"><span>Status:</span> <strong><?= ucfirst(str_replace('_', ' ', $res['status'])) ?></strong></div>
                                <div class="pop-footer">
                                    <span style="font-weight:700; font-size:12px;">₱<?= number_format($res['total_amount'], 2) ?></span>
                                    <a class="pop-link" onclick="openReservationModal(<?= $res['id'] ?>)">View Details &rarr;</a>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; else: ?>
                        <div class="t14-status-box vacant" title="Available">
                            <span>Vacant</span>
                        </div>
                    <?php endif; ?>
                </div>
                <?php 
                    $curr = strtotime('+1 day', $curr);
                endwhile; 
                ?>
            </div>

        <?php else: ?>
            <div class="timeline-14-grid week-grid">
                <?php
                $curr = strtotime($startDate);
                $endT = strtotime($endDate);
                while ($curr <= $endT):
                    $dStr = date('Y-m-d', $curr);
                    $isToday = ($dStr === $today);
                    $resList = $dateMap[$dStr] ?? [];
                    $hasRes = !empty($resList);
                ?>
                <div class="t14-col <?= $isToday ? 'is-today' : '' ?>" style="min-width: 55px; padding: 10px 4px;">
                    <span class="t14-day-name" style="font-size:11px;"><?= date('l', $curr) ?></span>
                    <span class="t14-date-num" style="font-size:15px; margin: 3px 0 6px 0;"><?= date('M j', $curr) ?></span>
                    
                    <?php if ($hasRes): foreach ($resList as $res): ?>
                        <div class="t14-status-box <?= $res['status'] ?>" style="height: 52px;" onclick="togglePopover(this, event)">
                            <span style="font-size:10px; font-weight:700;"><?= ($dStr === $res['check_in'] ? 'Check-In' : ($dStr === $res['check_out'] ? 'Check-Out' : 'In-House')) ?></span>
                            <span style="font-size:10px;"><?= htmlspecialchars($res['guest']) ?></span>
                            
                            <div class="bk-popover" onclick="event.stopPropagation()">
                                <div class="pop-title"><?= htmlspecialchars($res['guest']) ?></div>
                                <div class="pop-res-id">Res #<?= str_pad($res['id'], 6, '0', STR_PAD_LEFT) ?></div>
                                <div class="pop-row"><span>Dates:</span> <strong><?= htmlspecialchars(stayDate($res)) ?> – <?= htmlspecialchars(stayDate($res,true)) ?></strong></div>
                                <div class="pop-row"><span>Status:</span> <strong><?= ucfirst(str_replace('_', ' ', $res['status'])) ?></strong></div>
                                <div class="pop-footer">
                                    <span style="font-weight:700; font-size:12px;">₱<?= number_format($res['total_amount'], 2) ?></span>
                                    <a class="pop-link" onclick="openReservationModal(<?= $res['id'] ?>)">View Details &rarr;</a>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; else: ?>
                        <div class="t14-status-box vacant" style="height: 52px;">
                            <span style="font-weight:600;">Vacant</span>
                        </div>
                    <?php endif; ?>
                </div>
                <?php 
                    $curr = strtotime('+1 day', $curr);
                endwhile; 
                ?>
            </div>
        <?php endif; ?>

        <div class="cal-legend">
            <div class="legend-item"><div class="legend-dot" style="background:var(--color-occupied);"></div> Checked In (Occupied)</div>
            <div class="legend-item"><div class="legend-dot" style="background:var(--color-confirmed);"></div> Confirmed (Reserved)</div>
            <div class="legend-item"><div class="legend-dot" style="background:var(--color-completed);"></div> Completed</div>
            <div class="legend-item"><div class="legend-dot" style="background:var(--color-maint);"></div> Maintenance</div>
            <div class="legend-item"><div class="legend-dot" style="border: 2px solid var(--gold-primary); background: transparent;"></div> Today</div>
        </div>

    </div>

</div>

<script>
function togglePopover(elem, e) {
    if (e) e.stopPropagation();
    document.querySelectorAll('.cal-day-cell, .t14-status-box').forEach(el => {
        if (el !== elem) el.classList.remove('show-popover');
    });
    elem.classList.toggle('show-popover');
}

function openReservationModal(resId) {
    if (window.parent && window.parent.location) {
        window.parent.location.href = 'reservations.php?search=' + resId;
    } else {
        window.location.href = 'reservations.php?search=' + resId;
    }
}

document.addEventListener('click', function(e) {
    if (!e.target.closest('.cal-day-cell') && !e.target.closest('.t14-status-box')) {
        document.querySelectorAll('.cal-day-cell, .t14-status-box').forEach(el => {
            el.classList.remove('show-popover');
        });
    }
});
</script>

<script src="../assets/js/room-calendar.js?v=1"></script>
</body>
</html>
