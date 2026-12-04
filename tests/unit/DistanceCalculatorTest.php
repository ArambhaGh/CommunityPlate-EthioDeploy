<?php
require_once __DIR__ . '/../../src/Services/DistanceCalculator.php';

// Reference values: spherical law of cosines (R = 6371.0088 km), an independent formula, computed outside PHP.
// 'ellipsoid' values are Vincenty on WGS-84, to show the spherical model's real-world error stays small.
$refs = [
    ['Bengaluru to Mysuru',        12.9716, 77.5946, 12.2958, 76.6394, 128.017, 127.900],
    ['Delhi to Mumbai',            28.6139, 77.2090, 19.0760, 72.8777, 1148.096, 1144.526],
    ['London to Paris',            51.5074, -0.1278, 48.8566, 2.3522,  343.557, 343.923],
    ['Majestic to Indiranagar',    12.9767, 77.5713, 12.9784, 77.6408, 7.533, 7.543],
    ['One degree of longitude, equator', 0, 0, 0, 1,                   111.195, 111.319],
    ['Pole to pole',               90, 0, -90, 0,                      20015.114, 20003.931],
];
foreach ($refs as [$name, $a, $b, $c, $d, $cosines, $ellipsoid]) {
    $km = DistanceCalculator::haversineKm($a, $b, $c, $d);
    t("$name: matches independent formula", near($km, $cosines, 1e-5), "got $km, expected $cosines");
    t("$name: within 0.5% of the real ellipsoid", near($km, $ellipsoid, 0.005), "got $km vs $ellipsoid");
}

t('identical points are 0 km', DistanceCalculator::haversineKm(12.9716, 77.5946, 12.9716, 77.5946) == 0.0);
t('antipodal points are half the circumference', near(DistanceCalculator::haversineKm(0, 0, 0, 180), M_PI * DistanceCalculator::EARTH_RADIUS_KM, 1e-9));
t('antipodal rounding error does not break asin (no NaN)', !is_nan(DistanceCalculator::haversineKm(0.1, 0.2, -0.1, -179.8)));
t('crossing the antimeridian takes the short way', DistanceCalculator::haversineKm(0, 179.5, 0, -179.5) < 112);
t('numeric strings from the database are accepted', near(DistanceCalculator::haversineKm('12.97160000', '77.59460000', '12.29580000', '76.63940000'), 128.017, 1e-5));

mt_srand(42);
function rnd($lo, $hi) { return $lo + mt_rand() / mt_getrandmax() * ($hi - $lo); }
function randPoint() { return [rnd(-89.9, 89.9), rnd(-179.9, 179.9)]; }

$symmetric = true; $triangle = true; $nonNegative = true; $matchesCosines = true;
for ($i = 0; $i < 5000; $i++) {
    [$la, $lo] = randPoint(); [$lb, $lob] = randPoint(); [$lc, $loc] = randPoint();
    $ab = DistanceCalculator::haversineKm($la, $lo, $lb, $lob);
    $ba = DistanceCalculator::haversineKm($lb, $lob, $la, $lo);
    $bc = DistanceCalculator::haversineKm($lb, $lob, $lc, $loc);
    $ac = DistanceCalculator::haversineKm($la, $lo, $lc, $loc);
    if (abs($ab - $ba) > 1e-9) $symmetric = false;
    if ($ac > $ab + $bc + 1e-6) $triangle = false;
    if ($ab < 0 || $ab > M_PI * DistanceCalculator::EARTH_RADIUS_KM + 1e-6) $nonNegative = false;
    $x = sin(deg2rad($la)) * sin(deg2rad($lb)) + cos(deg2rad($la)) * cos(deg2rad($lb)) * cos(deg2rad($lob - $lo));
    $cos = DistanceCalculator::EARTH_RADIUS_KM * acos(max(-1, min(1, $x)));
    if ($ab > 50 && !near($ab, $cos, 1e-6)) $matchesCosines = false;
}
t('5000 random pairs: d(a,b) = d(b,a)', $symmetric);
t('5000 random triples: triangle inequality holds', $triangle);
t('5000 random pairs: 0 <= d <= half circumference', $nonNegative);
t('5000 random pairs: agrees with the law of cosines', $matchesCosines);

echo "-- invalid input\n";
foreach ([[91, 0], [-91, 0], [0, 181], [0, -181], [NAN, 0], [INF, 0], ['abc', 0], [null, 0], ['', 0]] as [$la, $lo]) {
    t('rejects (' . var_export($la, true) . ', ' . var_export($lo, true) . ')', throws(function () use ($la, $lo) { DistanceCalculator::haversineKm($la, $lo, 0, 0); }));
}
t('accepts boundary coordinates (90, 180)', DistanceCalculator::haversineKm(90, 180, -90, -180) >= 0);

echo "-- bounding box\n";
$missed = 0; $checked = 0; $inside = 0;
for ($i = 0; $i < 4000; $i++) {
    [$clat, $clng] = randPoint();
    $radius = rnd(0.5, 800);
    $box = DistanceCalculator::boundingBox($clat, $clng, $radius);
    for ($k = 0; $k < 5; $k++) {
        // scatter test points around the centre so many fall near the radius
        $plat = max(-90, min(90, $clat + rnd(-12, 12)));
        $plng = $clng + rnd(-18, 18);
        if ($plng > 180) $plng -= 360;
        if ($plng < -180) $plng += 360;
        $within = DistanceCalculator::haversineKm($clat, $clng, $plat, $plng) <= $radius;
        $in = DistanceCalculator::insideBox($box, $plat, $plng);
        $checked++;
        if ($in) $inside++;
        if ($within && !$in) $missed++;
    }
}
t("bounding box never excludes a point that is within the radius ($checked points)", $missed === 0, "$missed missed");
t('bounding box does reject far-away points (it is a useful filter)', $inside < $checked * 0.6, "$inside of $checked inside");

$blr = DistanceCalculator::boundingBox(12.9716, 77.5946, 10);
t('10 km box around Bengaluru spans about 0.18 degrees of latitude each way', near($blr['maxLat'] - 12.9716, 10 / 111.195, 1e-3));
t('Whitefield (about 15 km east) is outside a 10 km box', !DistanceCalculator::insideBox($blr, 12.9698, 77.7500));
t('Majestic (about 2.5 km west) is inside it', DistanceCalculator::insideBox($blr, 12.9767, 77.5713));
$wrap = DistanceCalculator::boundingBox(0, 179.9, 50);
t('box near the antimeridian wraps', $wrap['wraps'] === true);
t('wrapped box contains a point across the antimeridian', DistanceCalculator::insideBox($wrap, 0, -179.8));
t('wrapped box excludes a point on the far side of the planet', !DistanceCalculator::insideBox($wrap, 0, 0));
$pole = DistanceCalculator::boundingBox(89.9, 10, 50);
t('box over a pole covers every longitude', $pole['minLng'] == -180.0 && $pole['maxLng'] == 180.0);
t('radius 0 gives a degenerate box that still contains the centre', DistanceCalculator::insideBox(DistanceCalculator::boundingBox(12.9, 77.5, 0), 12.9, 77.5));
t('negative radius rejected', throws(function () { DistanceCalculator::boundingBox(0, 0, -1); }));
t('invalid centre rejected', throws(function () { DistanceCalculator::boundingBox(100, 0, 5); }));
