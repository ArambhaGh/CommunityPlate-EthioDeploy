<?php
/**
 * Migration runner.
 *
 *   php migrations/migrate.php --status          show applied / pending migrations
 *   php migrations/migrate.php --dry-run         print the SQL that would run, change nothing
 *   php migrations/migrate.php                   apply pending migrations (asks you to confirm a backup)
 *   php migrations/migrate.php --yes             same, without the prompt (scripts/tests)
 *   php migrations/migrate.php --create-admin    also create the first admin if the admins table is empty
 *   php migrations/migrate.php --to=004          apply only up to and including migration 004 (testing, staged rollouts)
 *
 * Each migration file runs once and is recorded in schema_migrations. Files are written to be
 * additive (CREATE ... IF NOT EXISTS). Nothing here drops tables or deletes rows.
 * After running, the script proves it: row counts of every pre-existing table must be unchanged.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden. Run from a terminal.');
}
define('APP_SKIP_SCHEMA_CHECK', true); // the runner is what brings the schema up to date
require_once __DIR__ . '/../config/database.php';

$dryRun      = in_array('--dry-run', $argv, true);
$assumeYes   = in_array('--yes', $argv, true);
$statusOnly  = in_array('--status', $argv, true);
$createAdmin = in_array('--create-admin', $argv, true);
$upTo = null;
foreach ($argv as $arg) {
    if (preg_match('/^--to=(\d{3})$/', $arg, $m)) {
        $upTo = $m[1];
    }
}

// Split a .sql file into statements. Files here use only whole-line comments and end statements with ';' at line end.
function split_sql($sql)
{
    $statements = [];
    $buffer = '';
    foreach (preg_split('/\R/', $sql) as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || strpos($trimmed, '--') === 0) {
            continue;
        }
        $buffer .= $line . "\n";
        if (substr($trimmed, -1) === ';') {
            $statements[] = trim($buffer);
            $buffer = '';
        }
    }
    if (trim($buffer) !== '') {
        $statements[] = trim($buffer);
    }
    return $statements;
}

// Replaces {{table.column}} with that column's real type in this database, so foreign keys always match
// (an INT UNSIGNED column cannot reference a BIGINT one). Returns [sql, unresolved placeholders].
function resolve_placeholders(PDO $conn, $sql)
{
    $unresolved = [];
    $resolved = preg_replace_callback('/\{\{([a-z_]+)\.([a-z_]+)\}\}/', function ($m) use ($conn, &$unresolved) {
        $stmt = $conn->prepare('SELECT COLUMN_TYPE FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
        $stmt->execute([$m[1], $m[2]]);
        $type = $stmt->fetchColumn();
        if ($type === false) {
            $unresolved[] = $m[1] . '.' . $m[2];
            return $m[0];
        }
        return $type;
    }, $sql);
    return [$resolved, $unresolved];
}

// Runs migrations/<name>.preflight.php if it exists. Returns a list of human-readable problems (empty = safe to go).
function run_preflight(PDO $conn, $name)
{
    $file = __DIR__ . '/' . $name . '.preflight.php';
    if (!is_file($file)) {
        return [];
    }
    $problems = [];
    foreach (require $file as [$description, $sql]) {
        try {
            $rows = $conn->query($sql)->fetchAll();
        } catch (PDOException $e) {
            $problems[] = "could not evaluate check '$description' yet: " . $e->getMessage();
            continue;
        }
        if ($rows) {
            $lines = array_map(function ($row) {
                return '    ' . json_encode($row);
            }, $rows);
            $problems[] = "$description:\n" . implode("\n", $lines);
        }
    }
    return $problems;
}

function table_exists(PDO $conn, $table)
{
    $stmt = $conn->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
    $stmt->execute([$table]);
    return (int)$stmt->fetchColumn() > 0;
}

function row_counts(PDO $conn, array $tables)
{
    $counts = [];
    foreach ($tables as $table) {
        if (table_exists($conn, $table)) {
            $counts[$table] = (int)$conn->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
        }
    }
    return $counts;
}

$conn = getDbConnection();
$version = $conn->query('SELECT VERSION()')->fetchColumn();
echo "Database: " . DB_NAME . "   Server: $version\n";

$applied = [];
if (table_exists($conn, 'schema_migrations')) {
    foreach ($conn->query('SELECT version, checksum FROM schema_migrations') as $row) {
        $applied[$row['version']] = $row['checksum'];
    }
}

$files = glob(__DIR__ . '/[0-9][0-9][0-9]_*.sql');
sort($files);

$pending = [];
foreach ($files as $file) {
    $name = basename($file, '.sql');
    $checksum = hash('sha256', file_get_contents($file));
    if (isset($applied[$name])) {
        if ($applied[$name] !== $checksum) {
            echo "WARNING: $name was edited after it was applied. Do not edit applied migrations; add a new one instead.\n";
        }
        echo "  applied  $name\n";
    } elseif ($upTo !== null && substr($name, 0, 3) > $upTo) {
        echo "  skipped  $name (after --to=$upTo)\n";
    } else {
        echo "  PENDING  $name\n";
        $pending[$name] = [$file, $checksum];
    }
}

if ($statusOnly) {
    exit(0);
}

if ($pending) {
    if ($dryRun) {
        foreach ($pending as $name => [$file, $checksum]) {
            echo "\n-- ===== $name (dry run: not executed) =====\n";
            foreach (run_preflight($conn, $name) as $problem) {
                echo "-- PRE-FLIGHT WOULD STOP THIS MIGRATION: $problem\n";
            }
            foreach (split_sql(file_get_contents($file)) as $statement) {
                [$statement, $unresolved] = resolve_placeholders($conn, $statement);
                echo $statement . "\n";
                if ($unresolved) {
                    echo "-- (placeholders for " . implode(', ', $unresolved) . " resolve once earlier migrations have created those tables)\n";
                }
                echo "\n";
            }
        }
        echo "Dry run complete. Nothing was changed.\n";
        exit(0);
    }

    if (!$assumeYes) {
        echo "\nThis changes the structure of '" . DB_NAME . "'. Have you taken a backup (mysqldump)? Type 'yes' to continue: ";
        if (trim((string)fgets(STDIN)) !== 'yes') {
            exit("Aborted. Nothing was changed.\n");
        }
    }

    $legacyTables = ['admins', 'donors', 'recipients', 'donations', 'reservations', 'feedback', 'flags', 'volunteers', 'volunteer_shifts'];
    $before = row_counts($conn, $legacyTables);

    $conn->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
        version VARCHAR(100) NOT NULL PRIMARY KEY,
        checksum CHAR(64) NOT NULL,
        applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    foreach ($pending as $name => [$file, $checksum]) {
        $problems = run_preflight($conn, $name);
        if ($problems) {
            fwrite(STDERR, "\nPRE-FLIGHT CHECK FAILED for $name. Nothing in this migration was changed.\n");
            foreach ($problems as $problem) {
                fwrite(STDERR, "  - $problem\n");
            }
            fwrite(STDERR, "Fix the data above by hand (or tell me and I will adjust), then run the migration again.\n");
            exit(3);
        }
        echo "\nApplying $name ...\n";
        foreach (split_sql(file_get_contents($file)) as $i => $statement) {
            try {
                [$statement, $unresolved] = resolve_placeholders($conn, $statement);
                if ($unresolved) {
                    throw new PDOException('Cannot resolve column type for ' . implode(', ', $unresolved) . ' (table or column missing)');
                }
                $conn->exec($statement);
            } catch (PDOException $e) {
                fwrite(STDERR, "FAILED on statement #" . ($i + 1) . " of $name:\n$statement\n\n" . $e->getMessage() . "\n");
                fwrite(STDERR, "Earlier statements in this file may already have applied (MySQL cannot roll back DDL).\n");
                fwrite(STDERR, "Fix the cause and re-run: migrations are written to be safe to repeat.\n");
                exit(1);
            }
        }
        $stmt = $conn->prepare('INSERT INTO schema_migrations (version, checksum) VALUES (?, ?)');
        $stmt->execute([$name, $checksum]);
        echo "  done\n";
    }

    // Data-preservation proof: nothing that existed before may have lost or gained rows.
    $after = row_counts($conn, array_keys($before));
    $changed = array_diff_assoc($before, $after);
    echo "\nRow counts of pre-existing tables:\n";
    foreach ($before as $table => $count) {
        echo sprintf("  %-18s before %-6d after %-6d %s\n", $table, $count, $after[$table], $count === $after[$table] ? 'OK' : 'CHANGED!');
    }
    if ($changed) {
        fwrite(STDERR, "ERROR: row counts changed. Restore from your backup and report this.\n");
        exit(2);
    }
} else {
    echo "\nDatabase is up to date.\n";
}

if ($createAdmin) {
    if (!table_exists($conn, 'admins')) {
        exit("No admins table yet.\n");
    }
    if ((int)$conn->query('SELECT COUNT(*) FROM admins')->fetchColumn() === 0) {
        $password = getenv('ADMIN_PASSWORD') ?: bin2hex(random_bytes(8));
        $stmt = $conn->prepare('INSERT INTO admins (username, password_hash) VALUES (?, ?)');
        $stmt->execute(['admin', password_hash($password, PASSWORD_DEFAULT)]);
        echo "\nCreated admin account. Username: admin   Password: $password\n";
        echo "Save this password now; it is stored only as a hash.\n";
    } else {
        echo "\nAn admin account already exists; none created.\n";
    }
}
