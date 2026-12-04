<?php
// Loaded by every entry point (via database.php / session.php). Safe to include more than once.
if (defined('APP_BOOTSTRAPPED')) {
    return;
}
define('APP_BOOTSTRAPPED', true);
define('APP_ROOT', dirname(__DIR__));

// Optional per-machine overrides (DB credentials, debug flag). Not committed to git.
if (is_file(__DIR__ . '/local.php')) {
    require __DIR__ . '/local.php';
}

// The newest migration this code needs. If the database is behind, pages show a clear message.
if (!defined('APP_REQUIRED_MIGRATION')) {
    define('APP_REQUIRED_MIGRATION', '006_api_tokens');
}

if (!defined('APP_DEBUG')) {
    define('APP_DEBUG', false);
}
// One timezone for PHP and MySQL so expiry comparisons agree. IST has no DST, so a fixed offset is exact.
if (!defined('APP_TIMEZONE')) {
    define('APP_TIMEZONE', 'Asia/Kolkata');
}
if (!defined('APP_DB_TZ_OFFSET')) {
    define('APP_DB_TZ_OFFSET', '+05:30');
}
date_default_timezone_set(APP_TIMEZONE);

error_reporting(E_ALL);
ini_set('display_errors', APP_DEBUG ? '1' : '0');
ini_set('log_errors', '1');

set_exception_handler(function ($e) {
    error_log('Uncaught ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        http_response_code(500);
    }
    echo APP_DEBUG ? htmlspecialchars($e->getMessage()) : 'Something went wrong. Please try again later.';
});

// URL path of the project folder, so redirects work whether the app lives at / or in a subfolder of htdocs.
function app_base_path()
{
    static $base = null;
    if ($base === null) {
        $docRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
        $root = realpath(APP_ROOT);
        $base = '';
        if ($docRoot && $root && strpos($root, $docRoot) === 0) {
            $base = str_replace('\\', '/', substr($root, strlen($docRoot)));
        }
    }
    return $base;
}

function app_url($path = '')
{
    return app_base_path() . '/' . ltrim($path, '/');
}

function redirect_to($path)
{
    header('Location: ' . app_url($path));
    exit();
}
