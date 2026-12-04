<?php
require_once __DIR__ . '/../../config/recipient_validation.php';

$valid = [
    'organization_name' => 'Asha Foundation', 'phone' => '+91 80 2667 7588', 'address' => '12 Gandhi Bazaar, Bengaluru',
    'latitude' => '12.9431', 'longitude' => '77.5725', 'capacity_meals' => '60', 'max_radius_km' => '10',
    'diet_requirement' => 'vegetarian', 'requires_nut_free' => '1', 'preferred_category_id' => '1',
];
$cats = [1, 2, 3];
function v($overrides, $cats) { global $valid; return validate_recipient_profile(array_merge($valid, $overrides), $cats); }
function hasError($overrides, $cats, $needle) { [, $errs] = v($overrides, $cats); foreach ($errs as $e) { if (stripos($e, $needle) !== false) return true; } return false; }

[$d, $e] = v([], $cats);
t('a complete valid profile has no errors', $e === [], implode('; ', $e));
t('values are normalised', $d['capacity_meals'] === 60 && $d['max_radius_km'] === 10.0 && $d['latitude'] === 12.9431 && $d['preferred_category_id'] === 1);
t('checkbox ticked becomes 1, absent becomes 0', $d['requires_nut_free'] === 1 && $d['requires_dairy_free'] === 0);
[$d] = v(['organization_name' => '   Seva Kitchen  '], $cats);
t('text is trimmed', $d['organization_name'] === 'Seva Kitchen');

echo "-- required fields\n";
t('missing organisation name rejected', hasError(['organization_name' => ''], $cats, 'organisation name'));
t('whitespace-only name rejected', hasError(['organization_name' => '   '], $cats, 'organisation name'));
t('overlong name rejected', hasError(['organization_name' => str_repeat('a', 256)], $cats, 'too long'));
t('missing address rejected', hasError(['address' => ''], $cats, 'address'));

echo "-- location (edge cases: missing and invalid coordinates)\n";
t('missing location rejected', hasError(['latitude' => '', 'longitude' => ''], $cats, 'location on the map'));
t('latitude without longitude rejected', hasError(['longitude' => ''], $cats, 'both latitude and longitude'));
t('latitude 91 rejected', hasError(['latitude' => '91'], $cats, 'out of range'));
t('longitude -181 rejected', hasError(['longitude' => '-181'], $cats, 'out of range'));
t('non-numeric latitude rejected', hasError(['latitude' => 'abc'], $cats, 'must be numbers'));
[$d, $e] = v(['latitude' => '0', 'longitude' => '0'], $cats);
t('(0, 0) is a valid coordinate and is accepted', $e === [] && $d['latitude'] === 0.0 && $d['longitude'] === 0.0);

echo "-- capacity (edge case: zero capacity)\n";
foreach (['0', '-5', '2.5', 'abc', '', '1000001', '99999999'] as $bad) {
    t("capacity '$bad' rejected", hasError(['capacity_meals' => $bad], $cats, 'Capacity'));
}
t('capacity 1 accepted (very small)', !hasError(['capacity_meals' => '1'], $cats, 'Capacity'));
t('capacity 1000000 accepted (very large)', !hasError(['capacity_meals' => '1000000'], $cats, 'Capacity'));

echo "-- radius\n";
foreach (['0', '-1', '201', 'abc'] as $bad) {
    t("radius '$bad' rejected", hasError(['max_radius_km' => $bad], $cats, 'pickup distance'));
}
[$d, $e] = v(['max_radius_km' => ''], $cats);
t('blank radius defaults to 15 km', $e === [] && $d['max_radius_km'] === 15.0);
[$d] = v(['max_radius_km' => '7.26'], $cats);
t('radius is rounded to one decimal', $d['max_radius_km'] === 7.3);

echo "-- diet, category, phone\n";
t('unknown diet requirement rejected', hasError(['diet_requirement' => 'pescatarian'], $cats, 'dietary requirement'));
[$d, $e] = v(['diet_requirement' => ''], $cats);
t('blank diet requirement means "any"', $e === [] && $d['diet_requirement'] === 'any');
t('unknown category rejected', hasError(['preferred_category_id' => '99'], $cats, 'category'));
t('non-numeric category rejected', hasError(['preferred_category_id' => '1 OR 1=1'], $cats, 'category'));
[$d, $e] = v(['preferred_category_id' => ''], $cats);
t('blank category is allowed (no preference)', $e === [] && $d['preferred_category_id'] === null);
t('bad phone rejected', hasError(['phone' => 'call me maybe'], $cats, 'phone'));
t('blank phone allowed', !hasError(['phone' => ''], $cats, 'phone'));

echo "-- hostile input\n";
[, $e] = validate_recipient_profile(['organization_name' => ['array'], 'capacity_meals' => ['1'], 'latitude' => [1], 'longitude' => [2]], $cats);
t('array values instead of strings do not crash and are rejected', count($e) >= 3);
[$d] = v(['organization_name' => '<script>alert(1)</script>'], $cats);
t('markup is kept as plain text (escaped on output, not mangled here)', $d['organization_name'] === '<script>alert(1)</script>');
