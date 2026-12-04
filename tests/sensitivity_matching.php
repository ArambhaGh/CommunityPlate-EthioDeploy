<?php
// How much do the weights matter?  php tests/sensitivity_matching.php
// For 60 synthetic donations x 200 synthetic recipients, scale each weight by 0.5 and 1.5 (and remove it entirely)
// and measure how often the top recommendation changes and how similar the top-10 order stays (Kendall tau).
require_once __DIR__ . '/../src/Services/MatchingEngine.php';

mt_srand(11);
function rf() { return mt_rand() / mt_getrandmax(); }
$now = 1000000;

$recipients = [];
for ($i = 1; $i <= 200; $i++) {
    $recipients[] = ['id' => $i, 'name' => "NGO $i", 'lat' => 12.9716 + (rf() - 0.5) * 0.3, 'lng' => 77.5946 + (rf() - 0.5) * 0.3,
        'capacity_meals' => mt_rand(10, 250), 'max_radius_km' => 6 + rf() * 20, 'diet_requirement' => ['any', 'any', 'any', 'vegetarian', 'vegan'][mt_rand(0, 4)],
        'requires_nut_free' => mt_rand(0, 5) === 0 ? 1 : 0, 'requires_dairy_free' => mt_rand(0, 7) === 0 ? 1 : 0,
        'preferred_category_id' => [null, null, 1, 2, 3][mt_rand(0, 4)], 'is_active' => 1, 'is_verified' => 1,
        'completed_count' => $c = mt_rand(0, 40), 'resolved_count' => $c + mt_rand(0, 10)];
}
$donations = [];
for ($i = 1; $i <= 60; $i++) {
    $donations[] = ['id' => $i, 'lat' => 12.9716 + (rf() - 0.5) * 0.25, 'lng' => 77.5946 + (rf() - 0.5) * 0.25,
        'quantity_meals' => [10, 25, 50, 80, 150][mt_rand(0, 4)], 'diet_type' => ['vegan', 'vegetarian', 'vegetarian', 'non_vegetarian', 'mixed'][mt_rand(0, 4)],
        'contains_nuts' => mt_rand(0, 3) === 0 ? 1 : 0, 'contains_dairy' => mt_rand(0, 3) === 0 ? 1 : 0, 'category_id' => [1, 2, 3][mt_rand(0, 2)],
        'deadline_ts' => $now + mt_rand(1, 10) * 1800];
}

function topIds($engine, $donation, $recipients, $now, $k = 10) {
    return array_slice(array_map(function ($r) { return $r['recipient_id']; }, $engine->rank($donation, $recipients, $now)['ranked']), 0, $k);
}
// Kendall tau-a over items present in both lists (1 = same order, -1 = reversed).
function tau(array $a, array $b) {
    $common = array_values(array_intersect($a, $b));
    $n = count($common);
    if ($n < 2) return 1.0;
    $posB = array_flip($b); $concordant = 0; $discordant = 0;
    for ($i = 0; $i < $n; $i++) for ($j = $i + 1; $j < $n; $j++) {
        ($posB[$common[$i]] < $posB[$common[$j]]) ? $concordant++ : $discordant++;
    }
    return ($concordant - $discordant) / ($concordant + $discordant);
}

$base = new MatchingEngine();
$baseline = [];
foreach ($donations as $d) $baseline[$d['id']] = topIds($base, $d, $recipients, $now);
$eligible = count(array_filter($baseline, function ($l) { return $l; }));
printf("%d donations with at least one eligible recipient (of %d); %d recipients.\n\n", $eligible, count($donations), count($recipients));
printf("%-28s %-16s %-22s\n", 'variation', 'top-1 changed', 'mean top-10 similarity');

$keys = ['w_distance' => 'distance', 'w_timeliness' => 'timeliness', 'w_capacity' => 'capacity', 'w_compatibility' => 'compatibility', 'w_reliability' => 'reliability'];
$variants = [];
foreach ($keys as $k => $label) {
    $variants["$label x0.5"] = [$k => MatchingEngine::DEFAULTS[$k] * 0.5];
    $variants["$label x1.5"] = [$k => MatchingEngine::DEFAULTS[$k] * 1.5];
}
foreach ($keys as $k => $label) $variants["$label removed (weight 0)"] = [$k => 0];
$variants['all weights equal'] = array_fill_keys(array_keys($keys), 0.2);
foreach ($variants as $name => $override) {
    $engine = new MatchingEngine($override);
    $changed = 0; $taus = [];
    foreach ($donations as $d) {
        $b = $baseline[$d['id']]; if (!$b) continue;
        $v = topIds($engine, $d, $recipients, $now);
        if (($v[0] ?? null) !== $b[0]) $changed++;
        $taus[] = tau($b, $v);
    }
    printf("%-28s %5.1f%%           %.3f\n", $name, 100 * $changed / $eligible, array_sum($taus) / count($taus));
}
