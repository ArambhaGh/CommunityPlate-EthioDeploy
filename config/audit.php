<?php
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/session.php';

// Records who did what. Never breaks the request: if the audit_log table is missing
// (migration 001 not applied yet) or the insert fails, the problem is logged and the action proceeds.
function audit_log($action, $entityType, $entityId = null, $details = null)
{
    try {
        $conn = getDbConnection();
        $role = currentRole() ?: 'anonymous';
        $actorId = $role === 'anonymous' ? null : ($_SESSION[$role . '_id'] ?? null);
        $stmt = $conn->prepare(
            "INSERT INTO audit_log (actor_role, actor_id, action, entity_type, entity_id, details, ip_address)
             VALUES (?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $role, $actorId, $action, $entityType, $entityId,
            $details === null ? null : json_encode($details),
            $_SERVER['REMOTE_ADDR'] ?? null,
        ]);
    } catch (Throwable $e) {
        error_log('audit_log failed: ' . $e->getMessage());
    }
}
