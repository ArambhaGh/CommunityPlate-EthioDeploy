<?php
require_once __DIR__ . '/bootstrap.php';

const SESSION_IDLE_TIMEOUT = 1800; // seconds of inactivity before the user is logged out

function isHttps()
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

if (session_status() === PHP_SESSION_NONE) {
    session_name('cp_session');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => isHttps(),
        'httponly' => true,   // JavaScript cannot read the session cookie
        'samesite' => 'Lax',  // browser won't send it on cross-site POSTs
    ]);
    ini_set('session.use_strict_mode', '1'); // reject session IDs the server did not issue
    session_start();

    if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > SESSION_IDLE_TIMEOUT) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['last_activity'] = time();
}

// --- Role-based login state -------------------------------------------------
// A session holds exactly one role at a time; loginSession() enforces that.

function loginSession($role, $userId)
{
    session_regenerate_id(true); // new ID on privilege change prevents session fixation
    unset($_SESSION['donor_id'], $_SESSION['recipient_id'], $_SESSION['admin_id'], $_SESSION['csrf_token']);
    $_SESSION['role'] = $role;
    $_SESSION[$role . '_id'] = (int)$userId;
}

function logoutSession()
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}

function currentRole()
{
    return $_SESSION['role'] ?? null;
}

function isDonorLoggedIn()
{
    return currentRole() === 'donor' && isset($_SESSION['donor_id']);
}

function isRecipientLoggedIn()
{
    return currentRole() === 'recipient' && isset($_SESSION['recipient_id']);
}

function isAdminLoggedIn()
{
    return currentRole() === 'admin' && isset($_SESSION['admin_id']);
}

function getDonorId()
{
    return isDonorLoggedIn() ? $_SESSION['donor_id'] : null;
}

function getRecipientId()
{
    return isRecipientLoggedIn() ? $_SESSION['recipient_id'] : null;
}

function getAdminId()
{
    return isAdminLoggedIn() ? $_SESSION['admin_id'] : null;
}

function requireDonorLogin()
{
    if (!isDonorLoggedIn()) {
        redirect_to('donor/login.php');
    }
}

function requireRecipientLogin()
{
    if (!isRecipientLoggedIn()) {
        redirect_to('recipient/login.php');
    }
}

function requireAdminLogin()
{
    if (!isAdminLoggedIn()) {
        redirect_to('admin/index.php');
    }
}

// --- CSRF protection --------------------------------------------------------
// Every state-changing form embeds a secret token tied to the session; the server rejects POSTs without it.

function csrf_token()
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field()
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
}

function csrf_require()
{
    $sent = $_POST['csrf_token'] ?? '';
    if (!is_string($sent) || empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $sent)) {
        http_response_code(403);
        exit('Your form expired or was invalid. Please go back, refresh the page and try again.');
    }
}

// --- One-shot messages shown after a POST-then-redirect ---------------------

function flash_set($type, $message)
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function flash_take()
{
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $flash;
}
