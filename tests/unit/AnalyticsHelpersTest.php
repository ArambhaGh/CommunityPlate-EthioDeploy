<?php
require_once __DIR__ . '/../../src/Services/AnalyticsService.php';
require_once __DIR__ . '/../../src/Services/DonationWorkflow.php';

echo "-- rate(): a missing denominator is 'not enough data', never 0%\n";
t('4 of 8 is 0.5', AnalyticsService::rate(4, 8) === 0.5);
t('0 of 5 is a real 0%', AnalyticsService::rate(0, 5) === 0.0);
t('x of 0 is null, not 0 and not a division error', AnalyticsService::rate(3, 0) === null && AnalyticsService::rate(0, 0) === null);
t('a negative denominator is treated as no data', AnalyticsService::rate(1, -2) === null);
t('5 of 5 is exactly 1', AnalyticsService::rate(5, 5) === 1.0);

echo "-- median()\n";
t('empty list gives null', AnalyticsService::median([]) === null);
t('one value is itself (as a float)', AnalyticsService::median([7]) === 7.0);
t('odd count: the middle value', AnalyticsService::median([9, 1, 5]) === 5.0);
t('even count: mean of the two middle values', AnalyticsService::median([10, 2, 4, 8]) === 6.0);
t('not thrown off by one huge outlier (unlike the average)', AnalyticsService::median([1, 2, 3, 4, 100000]) === 3.0);
t('works on unsorted input', AnalyticsService::median([30, 90, 60, 120, 10]) === 60.0);
t('floats work', abs(AnalyticsService::median([1.5, 2.5]) - 2.0) < 1e-12);

echo "-- monthBuckets()\n";
$prevTz = date_default_timezone_get();
date_default_timezone_set('Asia/Kolkata');
$b = AnalyticsService::monthBuckets(mktime(12, 0, 0, 10, 13, 2026), 12);
t('12 buckets, oldest first, ending with the current month', count($b) === 12 && $b[0]['key'] === '2025-11' && $b[11]['key'] === '2026-10');
t('labels are readable month names', $b[11]['label'] === 'Oct 2026' && $b[0]['label'] === 'Nov 2025');
t('every bucket starts on the 1st at midnight', array_reduce($b, function ($ok, $x) { return $ok && preg_match('/^\d{4}-\d{2}-01 00:00:00$/', $x['start']); }, true));
$b = AnalyticsService::monthBuckets(mktime(12, 0, 0, 1, 15, 2027), 12);
t('crosses a year boundary correctly (Feb 2026 to Jan 2027)', $b[0]['key'] === '2026-02' && $b[11]['key'] === '2027-01');
$b = AnalyticsService::monthBuckets(mktime(12, 0, 0, 3, 31, 2026), 12);
$keys = array_column($b, 'key');
t('on the 31st no month is skipped or repeated (naive "minus one month" would skip February)', count(array_unique($keys)) === 12 && in_array('2026-02', $keys, true) && $b[11]['key'] === '2026-03');
t('keys are strictly increasing', $keys === array_values(array_unique($keys)) && $keys === (function ($k) { sort($k); return $k; })($keys));
t('a single bucket is just this month', count(AnalyticsService::monthBuckets(mktime(12, 0, 0, 10, 13, 2026), 1)) === 1);
date_default_timezone_set($prevTz);

echo "-- AnalyticsService constants\n";
t('every lifecycle state is covered by the analytics list', AnalyticsService::LIFECYCLE_STATES === array_keys(DonationWorkflow::TRANSITIONS));
