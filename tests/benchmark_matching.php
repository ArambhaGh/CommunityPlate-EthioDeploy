<?php
// Measures ranking time and memory as the number of candidate recipients grows:  php tests/benchmark_matching.php
require_once __DIR__ . '/../src/Services/MatchingEngine.php';

mt_srand(2026);
function rf() { return mt_rand() / mt_getrandmax(); }
$engine = new MatchingEngine();
$now = 1000000;
$donation = ['id' => 1, 'lat' => 12.9716, 'lng' => 77.5946, 'quantity_meals' => 50, 'diet_type' => 'vegetarian',
    'contains_nuts' => 0, 'contains_dairy' => 0, 'category_id' => 1, 'deadline_ts' => $now + 4 * 3600];

function makeRecipients($n) {
    $out = [];
    for ($i = 1; $i <= $n; $i++) {
        $out[] = ['id' => $i, 'name' => "NGO $i", 'lat' => 12.9716 + (rf() - 0.5) * 0.4, 'lng' => 77.5946 + (rf() - 0.5) * 0.4,
            'capacity_meals' => mt_rand(5, 300), 'max_radius_km' => 8 + rf() * 25, 'diet_requirement' => ['any', 'any', 'vegetarian'][mt_rand(0, 2)],
            'requires_nut_free' => 0, 'requires_dairy_free' => 0, 'preferred_category_id' => [null, 1, 2][mt_rand(0, 2)], 'is_active' => 1, 'is_verified' => 1,
            'completed_count' => $c = mt_rand(0, 30), 'resolved_count' => $c + mt_rand(0, 8)];
    }
    return $out;
}

printf("PHP %s\n%-12s %-12s %-12s %-14s %-12s\n", PHP_VERSION, 'recipients', 'ranked', 'time (ms)', 'ms per 1000', 'peak MB');
$prev = null;
foreach ([100, 1000, 5000, 10000, 20000, 50000] as $n) {
    $recipients = makeRecipients($n);
    $best = INF;
    for ($run = 0; $run < 5; $run++) {
        $t0 = hrtime(true);
        $res = $engine->rank($donation, $recipients, $now);
        $best = min($best, (hrtime(true) - $t0) / 1e6);
    }
    printf("%-12d %-12d %-12.1f %-14.2f %-12.1f%s\n", $n, count($res['ranked']), $best, $best / $n * 1000, memory_get_peak_usage(true) / 1048576,
        $prev ? sprintf('   (x%.1f time for x%.1f input)', $best / $prev[1], $n / $prev[0]) : '');
    $prev = [$n, $best];
}
