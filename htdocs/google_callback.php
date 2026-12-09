<?php
require_once 'config/db.php';
require_once 'includes/auth.php';
require_once 'includes/booking_navigation.php';
$accountDeleteChallenge = $_SESSION['account_delete_challenge'] ?? null;
if (isset($_GET['error']) && $accountDeleteChallenge) {
    unset($_SESSION['account_delete_challenge'], $_SESSION['account_delete_proof'], $_SESSION['oauth_state']);
    setcookie('reserva_oauth_state', '', time() - 3600, '/');
    header('Location: user/profile.php?delete_error=google#delete-account');
    exit;
}

// Check if Google returned an error (e.g. user cancelled or denied account access)
if (isset($_GET['error'])) {
    setcookie('reserva_oauth_state', '', time() - 3600, '/');
    unset($_SESSION['oauth_state']);
    $err = $_GET['error'];
    $msg = ($err === 'access_denied') ? 'Google sign-in was cancelled.' : ('Google Sign-In Error: ' . $err);
    header('Location: login.php?err=' . urlencode($msg));
    exit;
}

// Verify state parameter to prevent CSRF
$expectedState = $_SESSION['oauth_state'] ?? ($_COOKIE['reserva_oauth_state'] ?? null);
if (!isset($_GET['state']) || empty($expectedState) || !hash_equals($expectedState, $_GET['state'])) {
    if ($accountDeleteChallenge) {
        unset($_SESSION['account_delete_challenge'], $_SESSION['account_delete_proof']);
        header('Location: user/profile.php?delete_error=google#delete-account');
        exit;
    }
    header('Location: login.php?err=' . urlencode('Invalid OAuth state. Please try logging in again.'));
    exit;
}
// Clear oauth state cookie
setcookie('reserva_oauth_state', '', time() - 3600, '/');

if (!isset($_GET['code'])) {
    header('Location: login.php?err=' . urlencode('No authorization code provided by Google.'));
    exit;
}

$code = $_GET['code'];

// 1. Exchange the code for an access token
$tokenUrl = 'https://oauth2.googleapis.com/token';
$postData = [
    'code' => $code,
    'client_id' => GOOGLE_CLIENT_ID,
    'client_secret' => GOOGLE_CLIENT_SECRET,
    'redirect_uri' => defined('GOOGLE_REDIRECT_URI') ? GOOGLE_REDIRECT_URI : (SITE_URL . '/google_callback.php'),
    'grant_type' => 'authorization_code'
];

$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, $tokenUrl);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postData));
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
$tokenResponse = curl_exec($ch);
$curlErr = curl_error($ch);
curl_close($ch);

$tokenData = json_decode($tokenResponse, true);

if (!isset($tokenData['access_token'])) {
    $detail = '';
    if (!empty($tokenData['error_description'])) {
        $detail = $tokenData['error_description'];
    } elseif (!empty($tokenData['error'])) {
        $detail = $tokenData['error'];
    } elseif (!empty($curlErr)) {
        $detail = $curlErr;
    }

    if (isset($tokenData['error']) && $tokenData['error'] === 'invalid_client') {
        $errText = 'Google Client Secret is invalid. Please check GOOGLE_CLIENT_SECRET in config/db.php.';
    } else {
        $errText = 'Failed to retrieve Google access token: ' . ($detail ?: 'Unknown error');
    }

    header('Location: login.php?err=' . urlencode($errText));
    exit;
}

$accessToken = $tokenData['access_token'];

// 2. Fetch the user's profile info using the access token
$profileUrl = 'https://www.googleapis.com/oauth2/v2/userinfo';
$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, $profileUrl);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_HTTPHEADER, ['Authorization: Bearer ' . $accessToken]);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
$profileResponse = curl_exec($ch);
curl_close($ch);

$profileData = json_decode($profileResponse, true);

if (!isset($profileData['email'])) {
    header('Location: login.php?err=' . urlencode('Failed to fetch profile details from Google.'));
    exit;
}

$googleId = $profileData['id'];
$email = trim(strtolower($profileData['email']));
$name = trim($profileData['name'] ?? '');
if (empty($name)) {
    $name = trim(($profileData['given_name'] ?? '') . ' ' . ($profileData['family_name'] ?? ''));
}
if (empty($name)) {
    $name = 'Carlo Reyes';
}
$picture = $profileData['picture'] ?? '';

// 3. Check if user already exists by email or google_id
$stmt = $pdo->prepare("SELECT * FROM reserva_users WHERE email = ? OR (google_id IS NOT NULL AND google_id = ?)");
$stmt->execute([$email, $googleId]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

// Verification returns to the same signed-in profile; it never switches accounts
// or registers a different Google identity during a deletion confirmation.
if ($accountDeleteChallenge) {
    unset($_SESSION['account_delete_challenge'], $_SESSION['oauth_state']);
    try {
        $_SESSION['account_delete_proof'] = accountGoogleProof($accountDeleteChallenge, $user ?: [], (string)$googleId, (int)($_SESSION['user_id'] ?? 0), time());
        session_regenerate_id(true);
        header('Location: user/profile.php?delete_verified=1#delete-account');
    } catch (InvalidArgumentException $error) {
        unset($_SESSION['account_delete_proof']);
        header('Location: user/profile.php?delete_error=google#delete-account');
    }
    exit;
}

session_regenerate_id(true);
unset($_SESSION['admin_pending'], $_SESSION['admin_csrf'], $_SESSION['admin_recovery_once'], $_SESSION['oauth_state']);

// Device detection for login history
$ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
$os = 'Unknown';
if (preg_match('/windows nt 10/i', $ua)) $os = 'Windows 11/10';
elseif (preg_match('/windows/i', $ua)) $os = 'Windows';
elseif (preg_match('/mac/i', $ua)) $os = 'macOS';
elseif (preg_match('/android/i', $ua)) $os = 'Android';
elseif (preg_match('/iphone|ipad/i', $ua)) $os = 'iOS';
elseif (preg_match('/linux/i', $ua)) $os = 'Linux';

$browser = 'Unknown';
if (preg_match('/edg/i', $ua)) $browser = 'Edge';
elseif (preg_match('/chrome/i', $ua)) $browser = 'Chrome';
elseif (preg_match('/safari/i', $ua)) $browser = 'Safari';
elseif (preg_match('/firefox/i', $ua)) $browser = 'Firefox';

$device = (preg_match('/mobile|android|iphone/i', $ua)) ? 'Mobile' : 'Desktop';
$ip = $_SERVER['REMOTE_ADDR'] ?? 'Unknown';

// Recognize authorized administrator emails
$adminEmails = ['admin@reserva.com', 'reservahotel.bookings@gmail.com'];
if (defined('MAIL_USERNAME') && filter_var(MAIL_USERNAME, FILTER_VALIDATE_EMAIL)) {
    $adminEmails[] = strtolower(MAIL_USERNAME);
}
$isAdminEmail = in_array(strtolower($email), $adminEmails, true);

if ($user) {
    try {
    $pdo->beginTransaction();
    $user = accountLockActiveUser($pdo, (int)$user['id']);
    // Elevate to admin if user email matches recognized hotel admin email
    if ($isAdminEmail && $user['role'] !== 'admin') {
        $pdo->prepare("UPDATE reserva_users SET role = 'admin' WHERE id = ?")->execute([$user['id']]);
        $user['role'] = 'admin';
    }

    // Update google_id if missing or update name if missing
    if (empty($user['google_id'])) {
        $pdo->prepare("UPDATE reserva_users SET google_id = ? WHERE id = ?")->execute([$googleId, $user['id']]);
    }
    if (empty($user['name']) && !empty($name)) {
        $pdo->prepare("UPDATE reserva_users SET name = ? WHERE id = ?")->execute([$name, $user['id']]);
        $user['name'] = $name;
    }
    if (empty($user['avatar']) && !empty($picture)) {
        $pdo->prepare("UPDATE reserva_users SET avatar = ? WHERE id = ?")->execute([$picture, $user['id']]);
        $user['avatar'] = $picture;
    }

    $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        header('Location: login.php?err=' . urlencode('This account is no longer available. Please sign in again.'));
        exit;
    }

    // Fully hydrate session
    $_SESSION['user_id'] = $user['id'];
    $_SESSION['name']    = $user['name'] ?: $name;
    $_SESSION['email']   = $user['email'];
    $_SESSION['role']    = $user['role'];
    $_SESSION['avatar']  = $user['avatar'] ?? '';
    if (isset($user['loyalty_points'])) {
        $_SESSION['loyalty_points'] = $user['loyalty_points'];
    }

    // Record login history
    $pdo->prepare("INSERT INTO reserva_login_history (user_id, ip_address, device, browser, os, location, status) VALUES (?, ?, ?, ?, ?, 'Google OAuth', 'successful')")
        ->execute([$user['id'], $ip, $device, $browser, $os]);

    if ($user['role'] === 'admin') {
        header('Location: ' . bookingAuthDestination($pdo, 'admin'));
    } else {
        header('Location: ' . bookingAuthDestination($pdo, 'user'));
    }
    exit;
} else {
    // New user registration via Google
    $roleToAssign = $isAdminEmail ? 'admin' : 'user';
    $insertStmt = $pdo->prepare("INSERT INTO reserva_users (name, email, google_id, role, avatar) VALUES (?, ?, ?, ?, ?)");
    $insertStmt->execute([$name, $email, $googleId, $roleToAssign, $picture]);
    $newUserId = $pdo->lastInsertId();

    $_SESSION['user_id'] = $newUserId;
    $_SESSION['name']    = $name;
    $_SESSION['email']   = $email;
    $_SESSION['role']    = $roleToAssign;
    $_SESSION['avatar']  = $picture;
    $_SESSION['loyalty_points'] = 0;
    $_SESSION['is_new_user'] = true;

    // Record login history
    $pdo->prepare("INSERT INTO reserva_login_history (user_id, ip_address, device, browser, os, location, status) VALUES (?, ?, ?, ?, ?, 'Google OAuth', 'successful')")
        ->execute([$newUserId, $ip, $device, $browser, $os]);

    if ($roleToAssign === 'admin') {
        header('Location: ' . bookingAuthDestination($pdo, 'admin'));
    } else {
        header('Location: ' . bookingAuthDestination($pdo, 'user'));
    }
    exit;
}
