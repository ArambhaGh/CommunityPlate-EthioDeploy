<?php
// CLI-only export of historical match outcomes for ML training.
// Run: php ml/export_training_data.php > ml/data/training_matches.csv
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once __DIR__ . '/../config/database.php';
$db = getDBConnection();
$columns = ['distance','timeliness','capacity','compatibility','reliability','label'];
$f = fopen('php://output', 'w');
fputcsv($f, $columns);

// Positive: an accepted match whose donation reached completed.
// Negative: an accepted match whose donation expired, or a recipient withdrawal.
// A mere suggested/declined match is not labelled as a failure.
$sql = "SELECT m.status AS match_status, d.lifecycle_status, m.score_breakdown
        FROM matches m
        JOIN donations d ON d.id = m.donation_id
        WHERE (m.status = 'accepted' AND d.lifecycle_status IN ('completed','expired'))
           OR m.status = 'withdrawn'";
foreach ($db->query($sql, PDO::FETCH_ASSOC) as $row) {
    $label = ($row['match_status'] === 'accepted' && $row['lifecycle_status'] === 'completed') ? 1 : 0;
    $breakdown = json_decode($row['score_breakdown'] ?: '{}', true);
    $factors = $breakdown['factors'] ?? [];
    $values = [];
    $valid = true;
    foreach (['distance','timeliness','capacity','compatibility','reliability'] as $key) {
        if (!isset($factors[$key]['value']) || !is_numeric($factors[$key]['value'])) { $valid = false; break; }
        $values[] = (float)$factors[$key]['value'];
    }
    if ($valid) fputcsv($f, array_merge($values, [$label]));
}
fclose($f);
