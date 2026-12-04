#!/usr/bin/env bash
# Runs tests/matching_db_test.php against a scratch database (created and dropped here).
set -u
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
MYSQL="${MYSQL:-mariadb -uroot}"
export DB_NAME=cp_match_test
$MYSQL -e "drop database if exists $DB_NAME; create database $DB_NAME character set utf8mb4;"
trap '$MYSQL -e "drop database if exists $DB_NAME;"' EXIT
php "$ROOT/migrations/migrate.php" --yes >/dev/null 2>&1 || { echo "migration failed"; exit 1; }
php "$ROOT/tests/matching_db_test.php"
