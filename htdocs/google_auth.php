<?php
require_once 'config/db.php';
require_once 'includes/auth.php';

$redirectUri = defined('GOOGLE_REDIRECT_URI') ? GOOGLE_REDIRECT_URI : (SITE_URL . '/google_callback.php');

// Quick diagnostic mode for developers
if (isset($_GET['debug']) || isset($_GET['info'])) {
    require_once __DIR__ . '/includes/favicon.php';
    echo "<!DOCTYPE html><html lang='en'><head>" . reservaFaviconLinks() . "<meta charset='UTF-8'><meta name='viewport' content='width=device-width, initial-scale=1.0'><title>Google OAuth Setup & Diagnostic — RESERVA</title>";
    echo "<style>
        body{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;padding:30px 15px;line-height:1.6;background:#0f172a;color:#f8fafc;}
        .card{background:#1e293b;border:1px solid #334155;border-radius:16px;padding:32px;max-width:760px;margin:0 auto;box-shadow:0 20px 40px rgba(0,0,0,0.35);}
        h2{margin-top:0;color:#f8fafc;display:flex;align-items:center;gap:10px;font-size:1.6rem;}
        .badge{background:#c8a951;color:#0f172a;font-size:12px;font-weight:700;padding:3px 10px;border-radius:20px;text-transform:uppercase;}
        .uri-box{background:#090d16;border:1px solid #334155;border-radius:10px;padding:12px 16px;margin:8px 0;display:flex;align-items:center;justify-content:space-between;gap:12px;}
        .uri-text{font-family:ui-monospace,SFMono-Regular,Consolas,monospace;font-size:13px;color:#38bdf8;word-break:break-all;}
        .copy-btn{background:#334155;color:#f8fafc;border:none;border-radius:8px;padding:6px 14px;font-size:12px;font-weight:600;cursor:pointer;transition:all .2s;white-space:nowrap;}
        .copy-btn:hover{background:#475569;}
        .copy-btn.copied{background:#10b981;color:#fff;}
        .notice{background:rgba(200,169,81,0.1);border:1px solid rgba(200,169,81,0.3);color:#fef08a;padding:18px;border-radius:12px;margin:24px 0;}
        .info-step{background:#0f172a;border:1px solid #334155;border-radius:12px;padding:16px;margin:12px 0;}
        .info-step strong{color:#c8a951;}
        .btn-action{display:inline-block;padding:12px 24px;background:#c8a951;color:#0f172a;border-radius:10px;text-decoration:none;font-weight:700;margin-top:16px;transition:all .2s;}
        .btn-action:hover{background:#e2c56b;}
        .account-note{background:rgba(56,189,248,0.1);border:1px solid rgba(56,189,248,0.3);color:#bae6fd;padding:16px;border-radius:12px;margin:20px 0;}
    </style></head><body>";
    echo "<div class='card'>";
    echo "<h2>🔍 Google OAuth 2.0 Diagnostic <span class='badge'>RESERVA</span></h2>";
    echo "<p style='color:#94a3b8;'>Resolve <strong>Error 400: redirect_uri_mismatch</strong> by whitelisting your redirect URIs in Google Cloud Console.</p>";
    
    echo "<div class='info-step'>";
    echo "<div style='font-size:13px;color:#94a3b8;margin-bottom:4px;'>Client ID currently in <code>config/db.php</code>:</div>";
    echo "<div class='uri-box'><span class='uri-text' id='cid'>" . htmlspecialchars(GOOGLE_CLIENT_ID) . "</span><button class='copy-btn' onclick='copyIt(\"cid\", this)'>Copy</button></div>";
    echo "</div>";

    echo "<h3 style='margin-top:24px;color:#f8fafc;font-size:1.1rem;'>1. Authorized Redirect URIs to add in Google Cloud:</h3>";
    echo "<p style='color:#94a3b8;font-size:13px;'>Add each of these URIs to prevent any mismatch regardless of how the site is accessed:</p>";

    $uris = [
        'uri1' => $redirectUri,
        'uri2' => 'http://localhost/RESERVA/google_callback.php',
        'uri3' => 'http://localhost/reserva/google_callback.php',
        'uri4' => 'http://127.0.0.1/RESERVA/google_callback.php',
        'uri5' => 'https://www.reservahotel.page/google_callback.php',
        'uri6' => 'https://reservahotel.page/google_callback.php'
    ];
    $uris = array_unique($uris);

    foreach ($uris as $key => $u) {
        $tag = ($u === $redirectUri) ? " <span style='color:#c8a951;font-size:11px;'>(Current Site URL)</span>" : "";
        echo "<div class='uri-box'>";
        echo "<div><span class='uri-text' id='{$key}'>" . htmlspecialchars($u) . "</span>{$tag}</div>";
        echo "<button class='copy-btn' onclick='copyIt(\"{$key}\", this)'>Copy</button>";
        echo "</div>";
    }

    echo "<h3 style='margin-top:24px;color:#f8fafc;font-size:1.1rem;'>2. Authorized JavaScript Origins:</h3>";
    echo "<div class='uri-box'><span class='uri-text' id='orig1'>http://localhost</span><button class='copy-btn' onclick='copyIt(\"orig1\", this)'>Copy</button></div>";
    echo "<div class='uri-box'><span class='uri-text' id='orig2'>http://127.0.0.1</span><button class='copy-btn' onclick='copyIt(\"orig2\", this)'>Copy</button></div>";
    echo "<div class='uri-box'><span class='uri-text' id='orig3'>https://www.reservahotel.page</span><button class='copy-btn' onclick='copyIt(\"orig3\", this)'>Copy</button></div>";
    echo "<div class='uri-box'><span class='uri-text' id='orig4'>https://reservahotel.page</span><button class='copy-btn' onclick='copyIt(\"orig4\", this)'>Copy</button></div>";

    echo "<div class='account-note'>";
    echo "<h4 style='margin:0 0 6px 0;color:#38bdf8;'>👤 Google Account Selection Status: ACTIVE</h4>";
    echo "<p style='margin:0;font-size:13px;'>The <code>'prompt' => 'select_account'</code> parameter is enabled in <code>google_auth.php</code>. As soon as Google verifies your redirect URI, Google will automatically display the account chooser screen so you can pick which Google account to log into.</p>";
    echo "</div>";

    echo "<div class='notice'>";
    echo "<h4 style='margin:0 0 8px 0;color:#fef08a;'>⚡ How to apply in Google Cloud Console:</h4>";
    echo "<ol style='margin:0;padding-left:20px;font-size:14px;color:#fef9c3;'>";
    echo "<li>Open <a href='https://console.cloud.google.com/apis/credentials' target='_blank' style='color:#c8a951;font-weight:700;'>Google Cloud Console Credentials</a> in your browser.</li>";
    echo "<li>Click on your OAuth 2.0 Web Client name.</li>";
    echo "<li>Under <strong>Authorized redirect URIs</strong>, paste the URIs above.</li>";
    echo "<li>Click <strong>SAVE</strong> at the bottom. Google updates within 1–2 minutes.</li>";
    echo "</ol>";
    echo "</div>";

    echo "<div style='display:flex;gap:12px;'>";
    echo "<a href='google_auth.php' class='btn-action'>Try Google Sign-In Now &rarr;</a>";
    echo "<a href='login.php' class='btn-action' style='background:#334155;color:#f8fafc;'>Back to Login</a>";
    echo "</div>";

    echo "</div>";
    echo "<script>
        function copyIt(id, btn) {
            var text = document.getElementById(id).innerText;
            navigator.clipboard.writeText(text).then(function() {
                var prev = btn.innerText;
                btn.innerText = 'Copied!';
                btn.classList.add('copied');
                setTimeout(function() {
                    btn.innerText = prev;
                    btn.classList.remove('copied');
                }, 2000);
            });
        }
    </script></body></html>";
    exit;
}

// Generate a random state token for CSRF protection
$_SESSION['oauth_state'] = bin2hex(random_bytes(16));
setcookie('reserva_oauth_state', $_SESSION['oauth_state'], [
    'expires' => time() + 900,
    'path' => '/',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Lax'
]);

$params = [
    'client_id' => GOOGLE_CLIENT_ID,
    'redirect_uri' => $redirectUri,
    'response_type' => 'code',
    'scope' => 'email profile',
    'state' => $_SESSION['oauth_state'],
    'access_type' => 'online',
    'prompt' => 'select_account'
];

$authUrl = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query($params);

header('Location: ' . $authUrl);
exit;
