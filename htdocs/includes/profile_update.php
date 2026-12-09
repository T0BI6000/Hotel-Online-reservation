<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Not authenticated.']);
    exit;
}

$profileActor = getCurrentUser($pdo);
if ($profileActor && $profileActor['role'] === 'admin') {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Use Admin Settings to review and verify changes with your Security PIN.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request.']);
    exit;
}

$name = trim($_POST['name'] ?? '');
$current_password = $_POST['current_password'] ?? '';
$new_password = $_POST['new_password'] ?? '';

if (empty($name)) {
    echo json_encode(['success' => false, 'message' => 'Name is required.']);
    exit;
}

if (empty($current_password)) {
    echo json_encode(['success' => false, 'message' => 'Current password is required.']);
    exit;
}

// Verify current password
try {
$pdo->beginTransaction();
$user = accountLockActiveUser($pdo, (int)$_SESSION['user_id']);

if (!$user || !password_verify($current_password, $user['password'])) {
    $pdo->rollBack();
    echo json_encode(['success' => false, 'message' => 'Current password is incorrect.']);
    exit;
}

if (!empty($new_password)) {
    $hash = password_hash($new_password, PASSWORD_DEFAULT);
    $update = $pdo->prepare("UPDATE reserva_users SET name = ?, password = ? WHERE id = ?");
    $result = $update->execute([$name, $hash, $_SESSION['user_id']]);
} else {
    $update = $pdo->prepare("UPDATE reserva_users SET name = ? WHERE id = ?");
    $result = $update->execute([$name, $_SESSION['user_id']]);
}
$pdo->commit();
} catch (Throwable $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    echo json_encode(['success' => false, 'message' => 'Your profile could not be saved. Please sign in again.']);
    exit;
}

if ($result) {
    $_SESSION['name'] = $name;
    echo json_encode([
        'success' => true,
        'message' => !empty($new_password) ? 'Profile and password updated!' : 'Profile updated!',
        'name' => $name,
        'initials' => strtoupper(substr($name, 0, 2))
    ]);
} else {
    echo json_encode(['success' => false, 'message' => 'Failed to update profile.']);
}
