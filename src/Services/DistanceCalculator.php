<?php
/**
 * Great-circle distance on a sphere (Haversine) plus a cheap bounding box used to discard
 * far-away candidates before the exact calculation.
 *
 * Haversine treats the Earth as a sphere of mean radius 6371.0088 km. Against the real ellipsoid
 * the error is at most about 0.5%, i.e. a few metres per kilometre: irrelevant when ranking NGOs
 * within a few kilometres of a donor, and much simpler to explain than Vincenty's formulae.
 */
class DistanceCalculator
{
    const EARTH_RADIUS_KM = 6371.0088;
    const KM_PER_DEGREE_LAT = 111.195; // 2 * pi * R / 360

    public static function isValidCoordinate($lat, $lng)
    {
        return is_numeric($lat) && is_numeric($lng)
            && is_finite((float)$lat) && is_finite((float)$lng)
            && $lat >= -90 && $lat <= 90 && $lng >= -180 && $lng <= 180;
    }

    /** Distance in kilometres between two points given in decimal degrees. O(1) time and space. */
    public static function haversineKm($lat1, $lng1, $lat2, $lng2)
    {
        if (!self::isValidCoordinate($lat1, $lng1) || !self::isValidCoordinate($lat2, $lng2)) {
            throw new InvalidArgumentException('Invalid coordinates');
        }

        $phi1 = deg2rad((float)$lat1);
        $phi2 = deg2rad((float)$lat2);
        $dPhi = $phi2 - $phi1;
        $dLambda = deg2rad((float)$lng2 - (float)$lng1);

        $a = sin($dPhi / 2) ** 2 + cos($phi1) * cos($phi2) * sin($dLambda / 2) ** 2;
        $a = min(1.0, max(0.0, $a)); // floating-point error can push 'a' just outside [0,1]

        return 2 * self::EARTH_RADIUS_KM * asin(sqrt($a));
    }

    /**
     * Smallest lat/lng rectangle that contains every point within $radiusKm of the centre.
     * Cheap to test (four comparisons, indexable in SQL), so it removes most candidates before Haversine runs.
     * Returns ['minLat','maxLat','minLng','maxLng','wraps']; when 'wraps' is true the longitude range
     * crosses the 180th meridian and a point matches if lng >= minLng OR lng <= maxLng.
     */
    public static function boundingBox($lat, $lng, $radiusKm)
    {
        if (!self::isValidCoordinate($lat, $lng) || !is_numeric($radiusKm) || $radiusKm < 0) {
            throw new InvalidArgumentException('Invalid centre or radius');
        }

        $dLat = $radiusKm / self::KM_PER_DEGREE_LAT;
        $minLat = max(-90.0, $lat - $dLat);
        $maxLat = min(90.0, $lat + $dLat);

        // Near a pole every longitude is within reach.
        if ($lat - $dLat <= -90 || $lat + $dLat >= 90) {
            return ['minLat' => $minLat, 'maxLat' => $maxLat, 'minLng' => -180.0, 'maxLng' => 180.0, 'wraps' => false];
        }

        // A degree of longitude is shortest at the box edge farthest from the equator, so use that latitude.
        $widestLat = max(abs($minLat), abs($maxLat));
        $dLng = rad2deg(asin(min(1.0, sin($radiusKm / self::EARTH_RADIUS_KM) / cos(deg2rad($widestLat)))));

        $minLng = $lng - $dLng;
        $maxLng = $lng + $dLng;
        $wraps = false;
        if ($minLng < -180) {
            $minLng += 360;
            $wraps = true;
        }
        if ($maxLng > 180) {
            $maxLng -= 360;
            $wraps = true;
        }
        if ($dLng >= 180) {
            return ['minLat' => $minLat, 'maxLat' => $maxLat, 'minLng' => -180.0, 'maxLng' => 180.0, 'wraps' => false];
        }
        return ['minLat' => $minLat, 'maxLat' => $maxLat, 'minLng' => $minLng, 'maxLng' => $maxLng, 'wraps' => $wraps];
    }

    public static function insideBox(array $box, $lat, $lng)
    {
        if ($lat < $box['minLat'] || $lat > $box['maxLat']) {
            return false;
        }
        return $box['wraps']
            ? ($lng >= $box['minLng'] || $lng <= $box['maxLng'])
            : ($lng >= $box['minLng'] && $lng <= $box['maxLng']);
    }
}
