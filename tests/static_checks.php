<?php
// Cheap structural checks that a syntax linter cannot do:  php tests/static_checks.php
//  1. Library files (config/, src/, includes/, migrations/) must not end with text after a closing tag:
//     PHP prints that text into the page, leaking source code and breaking headers.
//  2. No file may have output before its opening tag (a stray space or BOM breaks redirects and sessions).
//  3. Every POST form in the app must carry a CSRF token, and every file that reads $_POST must check it.
$root = dirname(__DIR__);
$pass = 0; $fail = 0;
function check($name, $ok, $detail = '') { global $pass, $fail; if ($ok) { $pass++; echo "  PASS  $name\n"; } else { $fail++; echo "  FAIL  $name" . ($detail ? "  ($detail)" : '') . "\n"; } }

$files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $path = $f->getPathname();
    if (substr($path, -4) !== '.php' || preg_match('#/(\.git|\.idea|tests)/#', $path)) continue;
    $files[] = $path;
}
sort($files);

echo "== Library files end cleanly\n";
$trailing = [];
foreach ($files as $path) {
    $rel = substr($path, strlen($root) + 1);
    if (!preg_match('#^(config|src|includes|migrations)/#', $rel)) continue;
    $s = file_get_contents($path);
    $lastClose = strrpos($s, '?>');
    $after = $lastClose === false ? '' : substr($s, $lastClose + 2);
    // text after the final closing tag is only legitimate if PHP re-opens later (templates switch in and out of PHP mode)
    if ($lastClose !== false && trim($after) !== '' && strpos($after, '<?php') === false) $trailing[] = $rel;
}
check('no config/src/includes/migrations file has text after a closing ?>', !$trailing, implode(', ', $trailing));

echo "== Nothing is printed before the opening tag\n";
$leading = [];
foreach ($files as $path) {
    $s = file_get_contents($path);
    if (strpos($s, '<?php') !== 0 && !preg_match('/^\s*<!DOCTYPE|^<\?php/', $s)) $leading[] = substr($path, strlen($root) + 1);
    if (substr($s, 0, 3) === "\xEF\xBB\xBF") $leading[] = substr($path, strlen($root) + 1) . ' (BOM)';
}
check('every file starts with <?php (no stray output, no BOM)', !$leading, implode(', ', $leading));

echo "== CSRF coverage\n";
$noToken = []; $noCheck = [];
foreach ($files as $path) {
    $rel = substr($path, strlen($root) + 1);
    $s = file_get_contents($path);
    if (preg_match_all('/<form[^>]*method="POST"[^>]*>(?!.{0,120}csrf_field)/is', $s, $m) && preg_match('/<form[^>]*method="POST"/i', $s)) {
        // every POST form opening tag must be followed (shortly) by csrf_field()
        preg_match_all('/<form[^>]*method="POST"[^>]*>(.{0,160})/is', $s, $forms);
        foreach ($forms[1] as $after) if (strpos($after, 'csrf_field') === false) { $noToken[] = $rel; break; }
    }
    if (preg_match('/\$_POST\b/', $s) && !preg_match('#^(config/(validation|recipient_validation)\.php)$#', $rel) && strpos($s, 'csrf_require') === false) $noCheck[] = $rel;
}
check('every POST form includes csrf_field()', !$noToken, implode(', ', array_unique($noToken)));
check('every file that reads $_POST calls csrf_require()', !$noCheck, implode(', ', $noCheck));

echo "\nResult: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
