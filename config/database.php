<?php
require_once __DIR__ . '/bootstrap.php';

// Credentials default to a stock XAMPP install. Override via environment variables or config/local.php.
if (!defined('DB_TYPE')) {
    $database_url = getenv('DATABASE_URL');

    if ($database_url) {
        $db_url = parse_url($database_url);

        if ($db_url === false || ($db_url['scheme'] ?? '') !== 'mysql') {
            throw new RuntimeException('Invalid MySQL DATABASE_URL configuration.');
        }

        define('DB_TYPE', 'mysql');
        define('DB_HOST', $db_url['host'] ?? 'localhost');
        define('DB_USER', rawurldecode($db_url['user'] ?? ''));
        define('DB_PASS', rawurldecode($db_url['pass'] ?? ''));
        define('DB_NAME', ltrim($db_url['path'] ?? '', '/'));
        define('DB_PORT', $db_url['port'] ?? 3306);
    } else {
        define('DB_TYPE', 'mysql');
        define('DB_HOST', getenv('DB_HOST') ?: 'localhost');
        define('DB_USER', getenv('DB_USER') ?: 'root');
        define('DB_PASS', getenv('DB_PASS') !== false ? getenv('DB_PASS') : '');
        define('DB_NAME', getenv('DB_NAME') ?: 'community_plate');
        define('DB_PORT', getenv('DB_PORT') ?: 3306);
    }
}

// One shared PDO connection per request.
function getDbConnection()
{
    static $conn = null;
    if ($conn !== null) {
        return $conn;
    }

    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ];

    try {
        if (DB_TYPE === 'pgsql') {
            $dsn = "pgsql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME;
            $conn = new PDO($dsn, DB_USER, DB_PASS, $options);
        } else {
            $dsn = "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME . ";charset=utf8mb4";
            $conn = new PDO($dsn, DB_USER, DB_PASS, $options);
            // Set the database session timezone after connecting.
            $conn->exec("SET time_zone = '" . APP_DB_TZ_OFFSET . "'");
        }
    } catch (PDOException $e) {
        // Log the real reason; never show connection details to visitors.
        error_log('Database connection failed: ' . $e->getMessage());
        http_response_code(500);
        exit('Service temporarily unavailable. Please try again later.');
    }

    if (DB_TYPE === 'mysql' && !defined('APP_SKIP_SCHEMA_CHECK')) {
        requireMigrationApplied($conn, APP_REQUIRED_MIGRATION);
    }

    return $conn;
}

// Helper function to execute prepared statements safely
function executePreparedQuery($conn, $sql, $params = [])
{
    try {
        $stmt = $conn->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    } catch (PDOException $e) {
        error_log("Database error: " . $e->getMessage());
        return false;
    }
}


// Verify required schema with one metadata query (rather than one query per column).
function requireMigrationApplied($conn, $version)
{
    $requiredSchema = [
        'matching_config' => ['config_key', 'config_value'],
        'matches' => ['id', 'donation_id', 'recipient_id', 'status'],
        'donations' => ['lifecycle_status'],
        'donation_status_history' => ['id', 'donation_id', 'to_status'],
        'pickups' => ['id', 'match_id', 'scheduled_at'],
        'notifications' => ['id', 'donor_id', 'recipient_id', 'type'],
        'api_tokens' => ['id', 'owner_type', 'owner_id', 'token_hash', 'expires_at'],
    ];

    try {
        $stmt = $conn->query(
            'SELECT table_name, column_name FROM information_schema.columns WHERE table_schema = DATABASE()'
        );
        $present = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $present[$row['table_name']][$row['column_name']] = true;
        }
        foreach ($requiredSchema as $table => $columns) {
            if (!isset($present[$table])) {
                throw new RuntimeException("Required table missing: $table");
            }
            foreach ($columns as $column) {
                if (!isset($present[$table][$column])) {
                    throw new RuntimeException("Required column missing: $table.$column");
                }
            }
        }
    } catch (Throwable $e) {
        error_log('Database schema is not ready for migration ' . $version . ': ' . $e->getMessage());
        http_response_code(503);
        exit('The database schema is incomplete. Administrator: run the pending database migrations.');
    }
}
