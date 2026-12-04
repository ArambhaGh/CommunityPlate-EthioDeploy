<?php
require_once __DIR__ . '/database.php';

// Login rate limiting backed by the login_attempts table (migration 001).
// Trade-off: locking by account name lets an attacker lock a victim out for the window;
// that is accepted here because the alternative is unlimited password guessing.
const LOGIN_MAX_FAILURES_PER_ACCOUNT = 5;
const LOGIN_MAX_FAILURES_PER_IP = 20;
const LOGIN_WINDOW_MINUTES = 15;

function login_is_locked($role, $identifier)
{
    try {
        $conn = getDbConnection();
        $window = LOGIN_WINDOW_MINUTES;

        $stmt = $conn->prepare(
            "SELECT COUNT(*) FROM login_attempts
             WHERE role = ? AND identifier = ? AND success = 0
               AND attempted_at > NOW() - INTERVAL $window MINUTE"
        );
        $stmt->execute([$role, strtolower($identifier)]);
        if ((int)$stmt->fetchColumn() >= LOGIN_MAX_FAILURES_PER_ACCOUNT) {
            return true;
        }

        $stmt = $conn->prepare(
            "SELECT COUNT(*) FROM login_attempts
             WHERE ip_address = ? AND success = 0
               AND attempted_at > NOW() - INTERVAL $window MINUTE"
        );
        $stmt->execute([$_SERVER['REMOTE_ADDR'] ?? '']);
        return (int)$stmt->fetchColumn() >= LOGIN_MAX_FAILURES_PER_IP;
    } catch (Throwable $e) {
        error_log('login_is_locked failed (is migration 001 applied?): ' . $e->getMessage());
        return false; // fails open only while the table is missing; run migrations/migrate.php
    }
}

function login_record($role, $identifier, $success)
{
    try {
        $conn = getDbConnection();
        $stmt = $conn->prepare("INSERT INTO login_attempts (role, identifier, ip_address, success) VALUES (?, ?, ?, ?)");
        $stmt->execute([$role, strtolower(substr($identifier, 0, 255)), $_SERVER['REMOTE_ADDR'] ?? '', $success ? 1 : 0]);
        if (mt_rand(1, 50) === 1) { // occasional cleanup keeps the table small
            $conn->exec("DELETE FROM login_attempts WHERE attempted_at < NOW() - INTERVAL 7 DAY");
        }
    } catch (Throwable $e) {
        error_log('login_record failed: ' . $e->getMessage());
    }
}

function login_locked_message()
{
    return 'Too many failed attempts. Please try again in ' . LOGIN_WINDOW_MINUTES . ' minutes.';
}
