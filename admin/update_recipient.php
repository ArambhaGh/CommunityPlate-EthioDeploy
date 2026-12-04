<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../config/audit.php';

requireAdminLogin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $recipientId = isset($_POST['recipient_id']) ? (int)$_POST['recipient_id'] : 0;
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';

    // Fixed whitelist: action => [SQL change, extra guard]
    $actions = [
        // An organisation can only be verified once it has a location and a capacity, otherwise it can never be matched.
        'verify'     => ['is_verified = 1', 'AND latitude IS NOT NULL AND capacity_meals > 0'],
        'unverify'   => ['is_verified = 0', ''],
        'activate'   => ['is_active = 1', ''],
        'deactivate' => ['is_active = 0', ''],
    ];

    if ($recipientId > 0 && isset($actions[$action])) {
        [$set, $guard] = $actions[$action];
        $conn = getDbConnection();
        $stmt = $conn->prepare("UPDATE recipients SET $set WHERE id = ? $guard");
        $stmt->execute([$recipientId]);

        if ($stmt->rowCount() > 0) {
            audit_log('recipient.' . $action, 'recipient', $recipientId);
            redirect_to('admin/recipients.php?msg=' . $action);
        }
        // rowCount 0: either nothing changed (already in that state) or the profile is incomplete.
        redirect_to('admin/recipients.php?msg=' . ($action === 'verify' ? 'incomplete' : 'nochange'));
    }
}

redirect_to('admin/recipients.php');
