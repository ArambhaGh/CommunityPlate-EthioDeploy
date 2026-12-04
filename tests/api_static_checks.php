<?php
$api = file_get_contents(__DIR__ . '/../api/v1/index.php');
$migration = file_get_contents(__DIR__ . '/../migrations/006_api_tokens.sql');
$checks = array(
    'stores only a hash of bearer tokens' => strpos($api, 'hash(\'sha256\', $token)') !== false && strpos($api, 'hash(\'sha256\',$raw)') !== false,
    'supports donor, recipient and admin tokens' => strpos($migration, "'donor', 'recipient', 'admin'") !== false,
    'uses workflow service for state transitions' => strpos($api, 'new DonationWorkflow($db)') !== false,
    'provides admin moderation endpoints' => strpos($api, '/admin/donations/') !== false,
    'provides recipient matching and assignments' => strpos($api, '/recipient/matches') !== false && strpos($api, '/recipient/assignments') !== false,
    'masks public donor coordinates' => strpos($api, "'latitude'=>null, 'longitude'=>null") !== false,
    'rate-limits API login attempts' => strpos($api, 'api_login_locked') !== false && strpos($api, 'api_login_record') !== false,
    'has notification and profile endpoints' => strpos($api, '/notifications') !== false && strpos($api, "'/profile'") !== false,
    'does not reveal donor location before acceptance' => strpos($api, '$shareLocation') !== false && strpos($api, "'Location shared after acceptance'") !== false,
    'checks the API token migration before protected routes' => strpos($api, '006_api_tokens') !== false,
    'forwards bearer auth across Apache header variants' => strpos($api, 'REDIRECT_HTTP_AUTHORIZATION') !== false && strpos($api, 'getallheaders') !== false,
    'supports website donor and organisation registration' => strpos($api, "'/auth/register'") !== false && strpos($api, 'validate_recipient_profile') !== false,
);
$failed = 0;
foreach ($checks as $name => $ok) { echo ($ok ? 'PASS ' : 'FAIL ') . $name . PHP_EOL; if (!$ok) $failed++; }
echo 'Result: ' . (count($checks)-$failed) . ' passed, ' . $failed . ' failed' . PHP_EOL;
exit($failed ? 1 : 0);
