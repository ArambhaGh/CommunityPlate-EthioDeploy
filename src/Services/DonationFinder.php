<?php
require_once __DIR__ . '/DistanceCalculator.php';
require_once __DIR__ . '/../../config/helpers.php';

/**
 * Candidate retrieval for the recipient side: which available donations are physically reachable?
 * Two stages: (1) SQL bounding box on indexed latitude/longitude discards most rows cheaply,
 * (2) exact Haversine distance removes the box's corners and gives the number shown to the user.
 * The matching engine (M6) builds on this same retrieval step.
 */
class DonationFinder
{
    /**
     * Available (approved, not past effective deadline) donations whose donor is within $radiusKm.
     * Each row gets 'distance_km'. Sorted nearest first; ties broken by earliest deadline, then id, so output is deterministic.
     */
    public static function nearby(PDO $conn, $lat, $lng, $radiusKm, $limit = 30)
    {
        $box = DistanceCalculator::boundingBox($lat, $lng, $radiusKm);
        $lngCondition = $box['wraps'] ? '(don.longitude >= ? OR don.longitude <= ?)' : 'don.longitude BETWEEN ? AND ?';

        $sql = "SELECT d.*, fc.name AS category_name, don.business_name, don.address AS donor_address,
                       don.latitude AS donor_lat, don.longitude AS donor_lng
                FROM donations d
                JOIN donors don ON d.donor_id = don.id
                LEFT JOIN food_categories fc ON d.food_category_id = fc.id
                WHERE d.lifecycle_status IN ('pending', 'matched')
                  AND " . SQL_EFFECTIVE_DEADLINE . " > NOW()
                  AND don.latitude BETWEEN ? AND ?
                  AND $lngCondition";
        $stmt = $conn->prepare($sql);
        $stmt->execute([$box['minLat'], $box['maxLat'], $box['minLng'], $box['maxLng']]);

        $results = [];
        foreach ($stmt->fetchAll() as $row) {
            $distance = DistanceCalculator::haversineKm($lat, $lng, $row['donor_lat'], $row['donor_lng']);
            if ($distance <= $radiusKm) {
                $row['distance_km'] = $distance;
                $results[] = $row;
            }
        }

        usort($results, function ($a, $b) {
            if ($a['distance_km'] != $b['distance_km']) {
                return $a['distance_km'] < $b['distance_km'] ? -1 : 1;
            }
            $deadlineCompare = strcmp(effectiveDeadline($a), effectiveDeadline($b));
            return $deadlineCompare !== 0 ? $deadlineCompare : $a['id'] - $b['id'];
        });

        return array_slice($results, 0, $limit);
    }

    /** Available donations whose donor has no location: they cannot be ranked by distance. */
    public static function unlocatedCount(PDO $conn)
    {
        $sql = "SELECT COUNT(*) FROM donations d JOIN donors don ON d.donor_id = don.id
                WHERE d.lifecycle_status IN ('pending', 'matched') AND " . SQL_EFFECTIVE_DEADLINE . " > NOW() AND don.latitude IS NULL";
        return (int)$conn->query($sql)->fetchColumn();
    }
}
