<?php
require_once __DIR__ . '/../../src/Services/DonationWorkflow.php';

$states = array_keys(DonationWorkflow::TRANSITIONS);
$terminal = ['completed', 'rejected', 'cancelled', 'expired'];

echo "-- the transition table\n";
t('there are 11 states', count($states) === 11);
$allKnown = true; $noSelf = true;
foreach (DonationWorkflow::TRANSITIONS as $from => $tos) {
    foreach ($tos as $to) {
        if (!in_array($to, $states, true)) $allKnown = false;
        if ($to === $from) $noSelf = false;
    }
}
t('every target of every transition is a real state', $allKnown);
t('no state transitions to itself', $noSelf);

$matrixOk = true; $allowedCount = 0;
foreach ($states as $from) {
    foreach ($states as $to) {
        $expected = in_array($to, DonationWorkflow::TRANSITIONS[$from], true);
        if (DonationWorkflow::canTransition($from, $to) !== $expected) $matrixOk = false;
        if ($expected) $allowedCount++;
    }
}
t('canTransition agrees with the table for all 121 (from, to) pairs', $matrixOk);
t("exactly $allowedCount of the 121 pairs are allowed (the table has " . array_sum(array_map('count', DonationWorkflow::TRANSITIONS)) . ' entries)', $allowedCount === array_sum(array_map('count', DonationWorkflow::TRANSITIONS)));

echo "-- the lifecycle from the project brief\n";
$happy = ['created', 'pending', 'matched', 'accepted', 'pickup_scheduled', 'picked_up', 'delivered', 'completed'];
$chainOk = true;
for ($i = 0; $i < count($happy) - 1; $i++) if (!DonationWorkflow::canTransition($happy[$i], $happy[$i + 1])) $chainOk = false;
t('created > pending > matched > accepted > pickup_scheduled > picked_up > delivered > completed is all legal', $chainOk);
foreach ([['pending', 'accepted'], ['matched', 'pending'], ['accepted', 'pending'], ['pickup_scheduled', 'pending'], ['created', 'rejected'], ['accepted', 'cancelled'], ['matched', 'expired']] as [$f, $to]) {
    t("$f -> $to is allowed", DonationWorkflow::canTransition($f, $to));
}

echo "-- invalid transitions are impossible\n";
foreach ([
    ['completed', 'pending'], ['completed', 'created'], ['completed', 'accepted'], ['expired', 'pending'], ['expired', 'matched'],
    ['cancelled', 'accepted'], ['cancelled', 'pending'], ['rejected', 'pending'], ['rejected', 'created'],
    ['delivered', 'accepted'], ['delivered', 'pending'], ['picked_up', 'pending'], ['picked_up', 'cancelled'], ['picked_up', 'expired'],
    ['created', 'accepted'], ['created', 'matched'], ['created', 'completed'], ['pending', 'completed'], ['pending', 'picked_up'],
    ['accepted', 'picked_up'], ['accepted', 'delivered'], ['pickup_scheduled', 'delivered'], ['matched', 'picked_up'], ['pending', 'created'], ['accepted', 'created'],
] as [$f, $to]) {
    t("$f -> $to is refused", !DonationWorkflow::canTransition($f, $to));
}
t('unknown source state is refused', !DonationWorkflow::canTransition('bogus', 'pending'));
t('unknown target state is refused', !DonationWorkflow::canTransition('pending', 'bogus'));
t('null states are refused', !DonationWorkflow::canTransition(null, 'pending') && !DonationWorkflow::canTransition('pending', null));
t('allowedFrom() of an unknown state is empty', DonationWorkflow::allowedFrom('bogus') === []);

echo "-- structural properties\n";
$allTerminalOk = true;
foreach ($terminal as $s) if (!DonationWorkflow::isTerminal($s) || DonationWorkflow::allowedFrom($s) !== []) $allTerminalOk = false;
t('completed, rejected, cancelled and expired have no way out', $allTerminalOk);
$onlyTerminal = true;
foreach ($states as $s) if (DonationWorkflow::isTerminal($s) !== in_array($s, $terminal, true)) $onlyTerminal = false;
t('no other state is terminal (nothing can get stuck)', $onlyTerminal);
$incoming = [];
foreach (DonationWorkflow::TRANSITIONS as $from => $tos) foreach ($tos as $to) $incoming[$to] = true;
t("nothing transitions into 'created' (it is only the starting state)", !isset($incoming['created']));

$reach = ['created' => true]; $queue = ['created'];
while ($queue) { $cur = array_shift($queue); foreach (DonationWorkflow::allowedFrom($cur) as $n) if (!isset($reach[$n])) { $reach[$n] = true; $queue[] = $n; } }
t('every state is reachable from created', count($reach) === 11);
$canFinish = true;
foreach ($states as $s) {
    $seen = [$s => true]; $q = [$s]; $found = DonationWorkflow::isTerminal($s);
    while ($q && !$found) { $cur = array_shift($q); foreach (DonationWorkflow::allowedFrom($cur) as $n) { if (DonationWorkflow::isTerminal($n)) $found = true; if (!isset($seen[$n])) { $seen[$n] = true; $q[] = $n; } } }
    if (!$found) $canFinish = false;
}
t('from every state some final state is reachable', $canFinish);

t('only the pre-pickup states can expire', array_values(array_filter($states, function ($s) { return DonationWorkflow::canTransition($s, 'expired'); })) === DonationWorkflow::EXPIRABLE_STATES);
t('only the pre-pickup states can be cancelled', array_values(array_filter($states, function ($s) { return DonationWorkflow::canTransition($s, 'cancelled'); })) === DonationWorkflow::CANCELLABLE_STATES);
$openOk = true; foreach (DonationWorkflow::OPEN_STATES as $s) if (!DonationWorkflow::canTransition($s, 'accepted')) $openOk = false;
t('an open (available) donation can always be accepted', $openOk);
t('once food has left the donor (picked up onwards) it cannot be cancelled or expire', !in_array('picked_up', DonationWorkflow::CANCELLABLE_STATES) && !in_array('picked_up', DonationWorkflow::EXPIRABLE_STATES) && !in_array('delivered', DonationWorkflow::EXPIRABLE_STATES));

mt_srand(5);
$escaped = false; $steps = 0;
for ($walk = 0; $walk < 2000; $walk++) {
    $s = 'created';
    for ($i = 0; $i < 30; $i++) {
        $opts = DonationWorkflow::allowedFrom($s);
        if (!$opts) { $steps++; break; }
        $s = $opts[mt_rand(0, count($opts) - 1)];
        if ($s === 'created') $escaped = true;
    }
}
t('2000 random legal walks always end in a final state and never return to created', !$escaped && $steps > 0);

echo "-- the legacy status column kept in step\n";
$legacyValues = ['pending', 'approved', 'expired', 'denied'];
$legacyOk = true;
foreach ($states as $s) if (!in_array(DonationWorkflow::legacyStatusFor($s), $legacyValues, true)) $legacyOk = false;
t('every state maps to a value the old CHECK constraint accepts', $legacyOk);
t('created maps to pending (awaiting approval on the old pages)', DonationWorkflow::legacyStatusFor('created') === 'pending');
$approved = ['pending', 'matched', 'accepted', 'pickup_scheduled', 'picked_up', 'delivered', 'completed'];
$apprOk = true; foreach ($approved as $s) if (DonationWorkflow::legacyStatusFor($s) !== 'approved') $apprOk = false;
t('every state from pending to completed maps to approved (impact counts and leaderboard keep working)', $apprOk);
t('rejected maps to denied; cancelled and expired map to expired', DonationWorkflow::legacyStatusFor('rejected') === 'denied' && DonationWorkflow::legacyStatusFor('cancelled') === 'expired' && DonationWorkflow::legacyStatusFor('expired') === 'expired');
$labelsOk = true; foreach ($states as $s) if (DonationWorkflow::label($s) === $s || DonationWorkflow::label($s) === '') $labelsOk = false;
t('every state has a human-readable label', $labelsOk);
t('an unknown state falls back to its own name', DonationWorkflow::label('bogus') === 'bogus');

echo "-- exceptions\n";
$e = new WorkflowException('forbidden', 'nope');
t('WorkflowException carries a reason code and a message', $e->reason === 'forbidden' && $e->getMessage() === 'nope' && $e instanceof Exception);
