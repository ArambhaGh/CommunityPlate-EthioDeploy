<?php
// Dependency-free unit test runner:  php tests/unit/run.php
// Pure functions only (no database, no web server).
$pass = 0; $fail = 0;
function t($name, $condition, $detail = '') {
    global $pass, $fail;
    if ($condition) { $pass++; echo "  PASS  $name\n"; }
    else { $fail++; echo "  FAIL  $name" . ($detail !== '' ? "  ($detail)" : '') . "\n"; }
}
function near($a, $b, $relTol) { return abs($a - $b) <= $relTol * max(abs($a), abs($b), 1e-12); }
function throws($fn) { try { $fn(); } catch (InvalidArgumentException $e) { return true; } return false; }

foreach (glob(__DIR__ . '/*Test.php') as $file) {
    echo "== " . basename($file, '.php') . "\n";
    require $file;
}
echo "\nResult: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
