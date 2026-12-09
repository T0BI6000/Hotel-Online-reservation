<?php
require_once '../config/db.php';
require_once '../includes/auth.php';
requireLogin();
requireAdmin();

header('Content-Type: application/json');

$lastId = intval($_GET['last_id'] ?? 0);

// Check if any new request inserted since lastId
$stmt = $pdo->prepare("SELECT COUNT(*) FROM reserva_guest_requests WHERE id > ? AND status = 'pending'");
$stmt->execute([$lastId]);
$newCount = $stmt->fetchColumn();

$maxId = $pdo->query("SELECT COALESCE(MAX(id), 0) FROM reserva_guest_requests")->fetchColumn();
$pendingTotal = $pdo->query("SELECT COUNT(*) FROM reserva_guest_requests WHERE status = 'pending'")->fetchColumn();
$overdueTotal = $pdo->query("SELECT COUNT(*) FROM reserva_guest_requests WHERE status = 'pending' AND TIMESTAMPDIFF(MINUTE, created_at, NOW()) > 15")->fetchColumn();

echo json_encode([
    'success' => true,
    'has_new' => ($newCount > 0),
    'max_id' => intval($maxId),
    'pending_count' => intval($pendingTotal),
    'overdue_count' => intval($overdueTotal)
]);
