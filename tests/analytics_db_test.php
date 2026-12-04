<?php
// Verifies every analytics number against a dataset whose expected values were worked out by hand.
// Run via tests/analytics_db_test.sh (scratch database).
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../src/Services/AnalyticsService.php';
require_once __DIR__ . '/../src/Services/DonationWorkflow.php';

$conn = getDbConnection();
$pass = 0; $fail = 0;
function t($name, $cond, $detail = '') { global $pass, $fail; if ($cond) { $pass++; echo "  PASS  $name\n"; } else { $fail++; echo "  FAIL  $name" . ($detail !== '' ? "  ($detail)" : '') . "\n"; } }
function q($sql, $params = []) { global $conn; $s = $conn->prepare($sql); $s->execute($params); return $s; }
function one($sql, $params = []) { return q($sql, $params)->fetchColumn(); }
function near($a, $b, $tol = 1e-9) { return $a !== null && abs($a - $b) <= $tol; }

$T = time();
$clock = function () use (&$T) { return $T; };
$an = new AnalyticsService($conn, $clock);

echo "== Empty database: no crashes, no invented numbers\n";
$o = $an->overview();
t('all counts are zero', $o['accounts']['donors'] === 0 && $o['donations']['total'] === 0 && $o['pickups']['resolved'] === 0);
t('every rate is null (not enough data), never 0%', $o['donations']['completion_rate'] === null && $o['donations']['expired_rate'] === null && $o['pickups']['success_rate'] === null);
t('averages are null, not 0', $o['matching_time']['average_minutes'] === null && $o['matching_time']['median_minutes'] === null && $o['match_distance']['average_km'] === null);
t('lists are empty', $o['categories'] === [] && $o['top_donors'] === [] && $o['reliable_recipients'] === []);
t('the trend has 12 zero-filled months', count($o['trends']['labels']) === 12 && array_sum($o['trends']['created']) === 0 && array_sum($o['trends']['completed']) === 0 && array_sum($o['trends']['meals']) == 0);
t('quantities are zero in every unit', array_sum($o['quantities']['redistributed']) == 0 && array_sum($o['quantities']['offered']) == 0);
$s = $an->summary();
t('the dashboard summary works on an empty database', $s['total_users'] === 0 && $s['pickup_success_rate'] === null && $s['average_match_distance_km'] === null && $s['meals_redistributed'] == 0);

echo "== Build a dataset with hand-computed answers\n";
function day($daysAgo) { global $T; return date('Y-m-d H:i:s', $T - $daysAgo * 86400); }
q("INSERT INTO admins (username, password_hash) VALUES ('a','h')");
foreach (['D1', 'D2', 'D3', 'D4'] as $i => $n) {
    q("INSERT INTO donors (business_name, contact_email, password_hash, address, latitude, longitude) VALUES (?,?,?,?,?,?)", [$n === 'D4' ? '<b>Evil</b> & Co' : "Donor $n", strtolower($n) . '@x.com', 'x', 'a', 12.97, 77.59]);
}
$D = []; foreach (q('SELECT id, contact_email FROM donors')->fetchAll() as $r) $D[strtoupper(substr($r['contact_email'], 0, 2))] = (int)$r['id'];
$R = [];
foreach ([['R1', 1, 1], ['R2', 1, 1], ['R3', 0, 1], ['R4', 1, 0]] as [$n, $ver, $act]) {
    q("INSERT INTO recipients (display_name, organization_name, email, password_hash, is_verified, is_active) VALUES (?,?,?,?,?,?)", [$n, "NGO $n", strtolower($n) . '@x.com', 'x', $ver, $act]);
    $R[$n] = (int)$conn->lastInsertId();
}
$A = [];
// [label, lifecycle, quantity, unit, category id, donor, created days ago]
foreach ([
    ['A1', 'completed', 40, 'meals', 1, 'D1', 5], ['A2', 'completed', 60, 'meals', 1, 'D1', 40], ['A3', 'completed', 10, 'kg', 3, 'D2', 70], ['A4', 'completed', null, null, null, 'D2', 100],
    ['A5', 'expired', 30, 'meals', 2, 'D1', 20], ['A6', 'cancelled', 20, 'meals', 1, 'D1', 15], ['A7', 'rejected', 50, 'meals', 1, 'D4', 3], ['A8', 'created', 25, 'meals', 1, 'D4', 1],
    ['A9', 'pending', 15, 'meals', 2, 'D1', 2], ['A10', 'matched', 12, 'meals', 1, 'D2', 2], ['A11', 'accepted', 8, 'meals', null, 'D2', 1], ['A12', 'picked_up', 5, 'meals', null, 'D2', 1],
] as [$label, $life, $qty, $unit, $cat, $donor, $ago]) {
    q("INSERT INTO donations (donor_id, description, pickup_start_time, pickup_end_time, status, lifecycle_status, quantity_value, quantity_unit, food_category_id, created_at) VALUES (?,?,?,?,?,?,?,?,?,?)",
        [$D[$donor], "Donation $label", day($ago + 1), day($ago - 1), DonationWorkflow::legacyStatusFor($life), $life, $qty, $unit, $cat, day($ago)]);
    $A[$label] = (int)$conn->lastInsertId();
}
// [donation, recipient, status, distance, responded days ago]
foreach ([['A1', 'R1', 'accepted', 2.0, 4], ['A2', 'R1', 'accepted', 4.0, 39], ['A3', 'R2', 'accepted', 6.0, 69], ['A4', 'R2', 'accepted', 3.0, 99], ['A5', 'R1', 'accepted', 5.0, 19],
          ['A6', 'R2', 'cancelled', 2.5, 14], ['A11', 'R1', 'accepted', 1.0, 1], ['A12', 'R2', 'accepted', 2.0, 1], ['A9', 'R2', 'withdrawn', 7.0, 2], ['A10', 'R2', 'withdrawn', 8.0, 2]] as [$a, $r, $st, $dist, $ago]) {
    q("INSERT INTO matches (donation_id, recipient_id, origin, status, score, distance_km, responded_at) VALUES (?,?,?,?,?,?,?)", [$A[$a], $R[$r], 'algorithm', $st, 80, $dist, day($ago)]);
}
// approval -> first acceptance, in minutes: A1 30, A2 90, A5 60, A11 120, A12 10 (A3, A4 are older rows with no timeline)
foreach (['A1' => 30, 'A2' => 90, 'A5' => 60, 'A11' => 120, 'A12' => 10] as $a => $mins) {
    $t0 = $T - 50 * 86400;
    q("INSERT INTO donation_status_history (donation_id, from_status, to_status, actor_role, created_at) VALUES (?, 'created', 'pending', 'admin', ?)", [$A[$a], date('Y-m-d H:i:s', $t0)]);
    q("INSERT INTO donation_status_history (donation_id, from_status, to_status, actor_role, created_at) VALUES (?, 'pending', 'accepted', 'recipient', ?)", [$A[$a], date('Y-m-d H:i:s', $t0 + $mins * 60)]);
}
$completedAgo = ['A1' => 4, 'A2' => 38, 'A3' => 68, 'A4' => 98];
foreach ($completedAgo as $a => $ago) {
    q("INSERT INTO donation_status_history (donation_id, from_status, to_status, actor_role, created_at) VALUES (?, 'delivered', 'completed', 'donor', ?)", [$A[$a], day($ago)]);
}

echo "== Accounts\n";
$acc = $an->accounts();
t('4 donors, 4 recipients, 1 admin', $acc['donors'] === 4 && $acc['recipients'] === 4 && $acc['admins'] === 1);
t('2 recipients are verified and active (R3 unverified, R4 deactivated)', $acc['verified_recipients'] === 2);
t('3 donors created a donation in the last 30 days (D1, D2, D4)', $acc['active_donors'] === 3, (string)$acc['active_donors']);
t('2 recipients accepted something in the last 30 days (R1, R2)', $acc['active_recipients'] === 2, (string)$acc['active_recipients']);

echo "== Donation counts and rates\n";
$d = $an->donationCounts();
t('12 donations in total', $d['total'] === 12);
t('4 completed, 1 expired, 1 cancelled, 1 rejected', $d['completed'] === 4 && $d['expired'] === 1 && $d['cancelled'] === 1 && $d['rejected'] === 1);
t('1 awaiting approval, 2 available (pending + matched), 3 not yet accepted', $d['awaiting_approval'] === 1 && $d['available'] === 2 && $d['not_yet_accepted'] === 3);
t('2 in progress (accepted + picked up)', $d['in_progress'] === 2);
t('finished = completed + expired + cancelled = 6', $d['finished'] === 6);
t('completion rate = 4 / 6', near($d['completion_rate'], 4 / 6));
t('expired rate = 1 / 6', near($d['expired_rate'], 1 / 6));
t('every state is present in the breakdown, even those with zero', count($d['by_state']) === 11 && $d['by_state']['pickup_scheduled'] === 0 && $d['by_state']['delivered'] === 0);
t('the breakdown adds up to the total', array_sum($d['by_state']) === $d['total']);

echo "== Quantities (never converted between units, never guessed)\n";
$qn = $an->quantities();
t('meals redistributed = 40 + 60 = 100', $qn['redistributed']['meals'] == 100);
t('the kg donation is reported in kg, not turned into meals', $qn['redistributed']['kg'] == 10 && $qn['redistributed']['litres'] == 0);
t('1 completed donation has no recorded quantity and is counted, not guessed', $qn['completed_without_quantity'] === 1);
t('meals offered (live, not rejected/awaiting) = 190', $qn['offered']['meals'] == 190, (string)$qn['offered']['meals']);
t('rejected and awaiting-approval donations are not counted as offered', $qn['offered']['meals'] != 265);
t('1 live donation has no quantity', $qn['offered_without_quantity'] === 1);

echo "== Pickups, matching time, distance\n";
$p = $an->pickups();
t('4 completed, 2 withdrawn, 1 expired after acceptance: 7 resolved', $p['completed'] === 4 && $p['withdrawn'] === 2 && $p['expired_after_accept'] === 1 && $p['resolved'] === 7);
t('a donor cancelling (A6) is NOT counted against the organisation', $p['resolved'] === 7);
t('pickup success rate = 4 / 7', near($p['success_rate'], 4 / 7));
$m = $an->matchingTime();
t('5 donations have both approval and acceptance on their timeline (older rows without a timeline are left out)', $m['count'] === 5);
t('average approval-to-acceptance = (30+90+60+120+10)/5 = 62 minutes', near($m['average_minutes'], 62.0));
t('median = 60 minutes (the outlier-resistant figure)', near($m['median_minutes'], 60.0));
$md = $an->matchDistance();
t('7 accepted matches', $md['count'] === 7);
t('average distance = (2+4+6+3+5+1+2)/7 = 23/7 km', near($md['average_km'], 23 / 7, 1e-6));
t('withdrawn and cancelled matches are not in the distance average', abs($md['average_km'] - (2 + 4 + 6 + 3 + 5 + 1 + 2 + 2.5 + 7 + 8) / 10) > 0.1);

echo "== Rankings\n";
$cats = $an->categories();
t('categories, most common first: Cooked meals 5, Not specified 3, Bakery 2, Fruits 1', json_encode($cats) === json_encode([['name' => 'Cooked meals', 'count' => 5], ['name' => 'Not specified', 'count' => 3], ['name' => 'Bakery and bread', 'count' => 2], ['name' => 'Fruits and vegetables', 'count' => 1]]), json_encode($cats));
t('the rejected donation is not counted in categories', array_sum(array_column($cats, 'count')) === 11);
$top = $an->topDonors();
t('top donors: D1 then D2 (tie on completed and live donations is broken by id); D4 (only rejected/awaiting) and D3 (none) are absent', count($top) === 2 && $top[0]['id'] === $D['D1'] && $top[1]['id'] === $D['D2'], json_encode($top));
t('D1: 5 live, 2 completed, 100 meals', $top[0]['live'] === 5 && $top[0]['completed'] === 2 && $top[0]['meals'] == 100);
t('D2: 5 live, 2 completed, 0 meals (its completed donations are kg and unknown)', $top[1]['live'] === 5 && $top[1]['completed'] === 2 && $top[1]['meals'] == 0);
$rel = $an->reliableRecipients();
t('reliable organisations: only those with outcomes (R3 and R4 have none)', count($rel) === 2);
t('R1 first: (2 + 3.5) / (3 + 5) = 0.6875', $rel[0]['id'] === $R['R1'] && near($rel[0]['score'], 0.6875) && $rel[0]['completed'] === 2 && $rel[0]['resolved'] === 3);
t('R2 second: (2 + 3.5) / (4 + 5) = 0.6111', $rel[1]['id'] === $R['R2'] && near($rel[1]['score'], 5.5 / 9) && $rel[1]['resolved'] === 4);
t('same formula as the matching engine uses', near($rel[0]['score'], (new MatchingEngine())->reliabilityScore(2, 3)));

echo "== Monthly trends (checked against independent bucketing)\n";
$tr = $an->monthlyTrends();
t('12 labelled months, oldest first', count($tr['labels']) === 12 && $tr['labels'][11] === date('M Y', $T));
$expectCreated = array_fill_keys(AnalyticsService::monthBuckets($T, 12) ? array_column(AnalyticsService::monthBuckets($T, 12), 'key') : [], 0);
$expectDone = $expectCreated; $expectMeals = $expectCreated;
foreach ([5, 40, 70, 100, 20, 15, 3, 1, 2, 2, 1, 1] as $ago) { $expectCreated[date('Y-m', $T - $ago * 86400)]++; }
foreach (['A1' => 40, 'A2' => 60, 'A3' => 0, 'A4' => 0] as $a => $meals) { $k = date('Y-m', $T - $completedAgo[$a] * 86400); $expectDone[$k]++; $expectMeals[$k] += $meals; }
t('donations created per month match', $tr['created'] === array_values($expectCreated), json_encode([$tr['created'], array_values($expectCreated)]));
t('donations completed per month match', $tr['completed'] === array_values($expectDone));
t('meals completed per month match (kg and unknown quantities contribute nothing)', array_map('floatval', $tr['meals']) == array_map('floatval', array_values($expectMeals)));
t('the monthly totals equal the overall totals', array_sum($tr['created']) === 12 && array_sum($tr['completed']) === 4 && array_sum($tr['meals']) == 100);

echo "== The dashboard summary\n";
$s = $an->summary();
t('8 registered accounts (4 donors + 4 organisations)', $s['total_users'] === 8);
t('12 donations, 4 completed, 3 pending, 1 expired', $s['total_donations'] === 12 && $s['completed_donations'] === 4 && $s['pending_donations'] === 3 && $s['expired_donations'] === 1);
t('100 meals redistributed, 3.29 km average match distance, 57% pickup success', $s['meals_redistributed'] == 100 && near($s['average_match_distance_km'], 23 / 7, 1e-6) && near($s['pickup_success_rate'], 4 / 7));
t('the summary agrees with the detailed views', $s['active_donors'] === $acc['active_donors'] && $s['pickups_resolved'] === $p['resolved']);

echo "== Analytics follow real workflow activity\n";
q("INSERT INTO donors (business_name, contact_email, password_hash, address, latitude, longitude) VALUES ('Live Donor','live@x.com','x','a',12.9716,77.5946)");
$live = (int)$conn->lastInsertId();
q("INSERT INTO recipients (display_name, organization_name, email, password_hash, latitude, longitude, capacity_meals, max_radius_km, is_verified, is_active) VALUES ('Live NGO','Live NGO','livengo@x.com','x',?,?,500,15,1,1)", [12.9716 + 3 / 111.195, 77.5946]);
$liveNgo = (int)$conn->lastInsertId();
$before = $an->overview();
$wf = new DonationWorkflow($conn, $clock);
q("INSERT INTO donations (donor_id, description, pickup_start_time, pickup_end_time, status, lifecycle_status, quantity_value, quantity_unit, diet_type, food_category_id, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)",
    [$live, 'Live flow', date('Y-m-d H:i:s', $T - 1800), date('Y-m-d H:i:s', $T + 8 * 3600), 'pending', 'created', 25, 'meals', 'vegetarian', 1, date('Y-m-d H:i:s', $T)]);
$id = (int)$conn->lastInsertId();
DonationWorkflow::recordCreated($conn, $id, 'donor', $live);
$wf->adminApprove($id, 1);
$T += 600;  $wf->accept($id, $liveNgo);
$T += 600;  $wf->schedulePickup($id, $liveNgo, date('Y-m-d H:i', $T + 3600));
$T += 600;  $wf->markPickedUp($id, 'donor', $live);
$T += 600;  $wf->markDelivered($id, $liveNgo);
$T += 600;  $wf->complete($id, 'donor', $live);
$after = $an->overview();
t('completed donations went up by exactly 1', $after['donations']['completed'] === $before['donations']['completed'] + 1);
t('meals redistributed went up by exactly 25', $after['quantities']['redistributed']['meals'] == $before['quantities']['redistributed']['meals'] + 25);
t('the matching-time sample grew by 1', $after['matching_time']['count'] === $before['matching_time']['count'] + 1);
$expectedAvg = (62.0 * 5 + 10.0) / 6;
t('the new acceptance came 10 minutes after approval; the average moved to (310 + 10) / 6', near($after['matching_time']['average_minutes'], $expectedAvg, 1e-6), (string)$after['matching_time']['average_minutes']);
t('the accepted-match distance sample grew and now includes the 3 km match', $after['match_distance']['count'] === 8 && near($after['match_distance']['average_km'], (23 + 3.0) / 8, 0.05));
t('pickup success improved: 5 of 8', near($after['pickups']['success_rate'], 5 / 8));
t('the new organisation appears among reliable recipients with 1 of 1', (function () use ($after, $liveNgo) { foreach ($after['reliable_recipients'] as $r) if ($r['id'] === $liveNgo) return $r['completed'] === 1 && $r['resolved'] === 1; return false; })());
t('this month\'s completed count rose by one', end($after['trends']['completed']) === end($before['trends']['completed']) + 1);

echo "\nResult: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
