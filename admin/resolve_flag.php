<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../config/audit.php';

requireAdminLogin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $flagId = isset($_POST['flag_id']) ? (int)$_POST['flag_id'] : 0;

    $conn = getDbConnection();
    $stmt = $conn->prepare("UPDATE flags SET status = 'resolved' WHERE id = ? AND status <> 'resolved'");
    $stmt->execute([$flagId]);
    if ($stmt->rowCount() > 0) {
        audit_log('flag.resolve', 'flag', $flagId);
    }
}

redirect_to('admin/flags.php');
