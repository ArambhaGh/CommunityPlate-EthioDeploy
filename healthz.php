<?php
// Liveness check for the PHP web process. Database readiness is checked by application/API requests.
http_response_code(200);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode(['ok' => true, 'service' => 'communityplate']);
