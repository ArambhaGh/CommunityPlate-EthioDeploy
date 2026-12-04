<?php
// Helper for the concurrency test: one process performs one workflow action at a chosen start time.
//   php tests/workflow_worker.php <accept|cancel|sweep> <donationId> <recipientId|actorId> <startAtMicrotime>
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../src/Services/DonationWorkflow.php';

[, $action, $donationId, $actor, $startAt] = $argv;
$conn = getDbConnection();
$wf = new DonationWorkflow($conn);
while (microtime(true) < (float)$startAt) { usleep(200); } // line all workers up so they really collide

try {
    if ($action === 'accept') { $wf->accept((int)$donationId, (int)$actor); }
    elseif ($action === 'cancel') { $wf->cancel((int)$donationId, 'donor', (int)$actor); }
    elseif ($action === 'sweep') { $wf->sweep(); }
    echo json_encode(['ok' => true]);
} catch (WorkflowException $e) {
    echo json_encode(['ok' => false, 'reason' => $e->reason]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'reason' => 'ERROR: ' . get_class($e) . ' ' . $e->getMessage()]);
}
