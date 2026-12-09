<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/review_identity.php';
header('Content-Type: application/json');

$roomId = intval($_GET['room_id'] ?? 0);

try {
    if ($roomId > 0) {
        // Room-specific reviews
        $stmt = $pdo->prepare("
            SELECT rev.*, u.name, u.avatar, r.room_type, r.room_number
            FROM reserva_reviews rev
            JOIN reserva_users u ON rev.user_id = u.id
            JOIN reserva_rooms r ON rev.room_id = r.id
            WHERE rev.room_id = ?
            ORDER BY rev.created_at DESC
        ");
        $stmt->execute([$roomId]);
        $reviews = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $statsStmt = $pdo->prepare("
            SELECT COALESCE(AVG(rating), 0) as avg_rating, COUNT(id) as total_reviews
            FROM reserva_reviews
            WHERE room_id = ?
        ");
        $statsStmt->execute([$roomId]);
        $stats = $statsStmt->fetch(PDO::FETCH_ASSOC);
    } else {
        // All hotel reviews
        $stmt = $pdo->query("
            SELECT rev.*, u.name, u.avatar, r.room_type, r.room_number
            FROM reserva_reviews rev
            JOIN reserva_users u ON rev.user_id = u.id
            JOIN reserva_rooms r ON rev.room_id = r.id
            ORDER BY rev.created_at DESC
            LIMIT 50
        ");
        $reviews = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $statsStmt = $pdo->query("
            SELECT COALESCE(AVG(rating), 0) as avg_rating, COUNT(id) as total_reviews
            FROM reserva_reviews
        ");
        $stats = $statsStmt->fetch(PDO::FETCH_ASSOC);
    }

    $formatted = [];
    foreach ($reviews as $rev) {
        // Extract tags if present
        $rawComment = $rev['comment'] ?? '';
        $tags = [];
        if (preg_match('/\[Tags:\s*(.*?)\]/s', $rawComment, $matches)) {
            $tags = array_map('trim', explode(',', $matches[1]));
            $cleanComment = trim(str_replace($matches[0], '', $rawComment));
        } else {
            $cleanComment = $rawComment;
        }

        $identity = publicReviewIdentity($rev['name'] ?? null);

        $formatted[] = [
            'id' => $rev['id'],
            'name' => $identity['name'],
            'initials' => $identity['initials'],
            'avatar' => $rev['avatar'],
            'room_type' => $rev['room_type'],
            'room_number' => $rev['room_number'],
            'rating' => floatval($rev['rating']),
            'comment' => $cleanComment,
            'tags' => $tags,
            'date' => date('M d, Y', strtotime($rev['created_at'])),
            'time_ago' => timeAgo($rev['created_at'])
        ];
    }

    echo json_encode([
        'success' => true,
        'avg_rating' => round(floatval($stats['avg_rating'] ?? 0), 1),
        'total_reviews' => intval($stats['total_reviews'] ?? 0),
        'reviews' => $formatted
    ]);
} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}

function timeAgo($datetime) {
    $timestamp = strtotime($datetime);
    $diff = time() - $timestamp;
    if ($diff < 60) return 'Just now';
    if ($diff < 3600) return floor($diff / 60) . ' mins ago';
    if ($diff < 86400) return floor($diff / 3600) . ' hours ago';
    if ($diff < 2592000) return floor($diff / 86400) . ' days ago';
    return date('M d, Y', $timestamp);
}
