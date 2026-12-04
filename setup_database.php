<?php
// Retired. The old script was written for PostgreSQL (it fails on MariaDB) and dropped every table.
// Use the non-destructive migration runner instead:
//   php migrations/migrate.php --status
//   php migrations/migrate.php --create-admin      (fresh database only creates the first admin)
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
}
exit("setup_database.php has been retired. Run: php migrations/migrate.php\n");
