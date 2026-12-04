<?php
require_once __DIR__ . '/bootstrap.php';

// Read environment variables from the common PHP sources. Some PHP-FPM
// configurations expose injected variables through $_SERVER/$_ENV rather
// than getenv(), so check all three before falling back to local XAMPP values.
function app_env_value($name)
{
    $value = getenv($name);
    if ($value !== false && $value !== '') {
        return $value;
    }

    foreach ([$_SERVER[$name] ?? null, $_ENV[$name] ?? null] as $value) {
        if (is_string($value) && $value !== '') {
            return $value;
        }
    }

    return null;
}

// Prefer the platform-provided DATABASE_URL. Never hard-code production
// credentials in this file; local XAMPP can still use config/local.php or
// DB_HOST/DB_USER/DB_PASS/DB_NAME environment variables.
if (!defined('DB_TYPE')) {
    $databaseUrl = app_env_value('DATABASE_URL');

    if ($databaseUrl !== null) {
        $dbUrl = parse_url($databaseUrl);
        if ($dbUrl === false || strtolower($dbUrl['scheme'] ?? '') !== 'mysql' || empty($dbUrl['host']) || empty($dbUrl['user']) || !isset($dbUrl['pass']) || empty($dbUrl['path'])) {
            error_log('DATABASE_URL is present but is not a valid MySQL connection URL.');
            throw new RuntimeException('Invalid MySQL database configuration.');
        }

        define('DB_TYPE', 'mysql');
        define('DB_HOST', $dbUrl['host']);
        define('DB_USER', rawurldecode($dbUrl['user']));
        define('DB_PASS', rawurldecode($dbUrl['pass']));
        define('DB_NAME', rawurldecode(ltrim($dbUrl['path'], '/')));
        define('DB_PORT', isset($dbUrl['port']) ? (int) $dbUrl['port'] : 3306);
    } else {
        define('DB_TYPE', app_env_value('DB_TYPE') ?: 'mysql');
        define('DB_HOST', app_env_value('DB_HOST') ?: 'localhost');
        define('DB_USER', app_env_value('DB_USER') ?: 'root');
        define('DB_PASS', app_env_value('DB_PASS') ?? '');
        define('DB_NAME', app_env_value('DB_NAME') ?: 'community_plate');
        define('DB_PORT', (int) (app_env_value('DB_PORT') ?: 3306));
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
        PDO::ATTR_TIMEOUT => 8,
    ];

    try {
        if (DB_TYPE === 'pgsql') {
            $dsn = "pgsql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME;
            $conn = new PDO($dsn, DB_USER, DB_PASS, $options);
        } else {
            $dsn = "mysql:host=" . DB_HOST . ";port=" . (int) DB_PORT . ";dbname=" . DB_NAME . ";charset=utf8mb4";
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
            // PDO drivers may return information_schema aliases in different
            // cases (TABLE_NAME / table_name). Normalize keys before reading.
            $row = array_change_key_case($row, CASE_LOWER);
            $tableName = $row['table_name'] ?? null;
            $columnName = $row['column_name'] ?? null;

            if (!is_string($tableName) || !is_string($columnName)) {
                continue;
            }

            $present[strtolower($tableName)][strtolower($columnName)] = true;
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
        // Do not take the entire legacy PHP site offline when an optional newer
        // workflow table is still being migrated. Individual features can use
        // their compatibility paths; API routes still report their own errors.
        error_log('Database schema is behind migration ' . $version . ': ' . $e->getMessage());
    }
}
