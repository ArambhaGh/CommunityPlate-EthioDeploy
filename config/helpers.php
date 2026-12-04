<?php
// Helper functions used throughout the application

// A donation stops being available at the EARLIER of its pickup window end and its food-safe-until time.
// Unqualified column names so it works in single-table queries and in joins with the donors table.
const SQL_EFFECTIVE_DEADLINE = 'LEAST(pickup_end_time, COALESCE(expires_at, pickup_end_time))';

const FOOD_UNITS = ['meals' => 'meals', 'kg' => 'kg', 'items' => 'items', 'litres' => 'litres'];
const DIET_TYPES = [
    'vegan' => 'Vegan',
    'vegetarian' => 'Vegetarian',
    'non_vegetarian' => 'Non-vegetarian',
    'mixed' => 'Mixed (veg and non-veg)',
];
const STORAGE_CONDITIONS = [
    'room_temp' => 'Room temperature',
    'refrigerated' => 'Refrigerated',
    'frozen' => 'Frozen',
    'hot' => 'Kept hot',
];

// Expire donations past their effective deadline (and auto-complete unconfirmed deliveries) through the workflow,
// so each change gets a history row and the right notifications.
function updateExpiredDonations($conn) {
    require_once __DIR__ . '/../src/Services/DonationWorkflow.php';
    (new DonationWorkflow($conn))->sweep();
}

// Legacy dietary checkboxes kept in step with the structured diet_type (the home-page filters still use them).
function dietFlagsFromType($dietType) {
    return [
        'is_vegan' => $dietType === 'vegan' ? 1 : 0,
        'is_vegetarian' => in_array($dietType, ['vegan', 'vegetarian', 'mixed'], true) ? 1 : 0,
        'is_Non_Veg' => in_array($dietType, ['non_vegetarian', 'mixed'], true) ? 1 : 0,
    ];
}

// "40 meals" for new donations; falls back to the donor's original free text for older ones.
function formatQuantity($donation) {
    if (isset($donation['quantity_value']) && $donation['quantity_value'] !== null && !empty($donation['quantity_unit'])) {
        $number = rtrim(rtrim(number_format((float)$donation['quantity_value'], 2, '.', ''), '0'), '.');
        return $number . ' ' . $donation['quantity_unit'];
    }
    return isset($donation['quantity']) ? (string)$donation['quantity'] : '';
}

// Earlier of pickup end and food-safe-until, as a 'Y-m-d H:i:s' string.
function effectiveDeadline($donation) {
    $deadline = $donation['pickup_end_time'];
    if (!empty($donation['expires_at']) && strtotime($donation['expires_at']) < strtotime($deadline)) {
        $deadline = $donation['expires_at'];
    }
    return $deadline;
}

// Extra detail lines (category, diet, storage, safe-until) as escaped HTML; empty fields are skipped.
function donationExtraDetailsHtml($donation) {
    $lines = [];
    if (!empty($donation['category_name'])) {
        $lines[] = '<strong>Category:</strong> ' . sanitize($donation['category_name']);
    }
    if (!empty($donation['diet_type']) && isset(DIET_TYPES[$donation['diet_type']])) {
        $lines[] = '<strong>Diet:</strong> ' . sanitize(DIET_TYPES[$donation['diet_type']]);
    }
    if (!empty($donation['storage_condition']) && isset(STORAGE_CONDITIONS[$donation['storage_condition']])) {
        $lines[] = '<strong>Storage:</strong> ' . sanitize(STORAGE_CONDITIONS[$donation['storage_condition']]);
    }
    if (!empty($donation['expires_at'])) {
        $lines[] = '<strong>Food safe until:</strong> ' . sanitize(formatDate($donation['expires_at']));
    }
    return $lines ? '<br>' . implode('<br>', $lines) : '';
}

// Donors ranked by donations that actually reached people (completed), then by real meals delivered.
// Meals are only counted for donations recorded in meals; nothing is estimated.
function getTopDonors($conn, $limit = 10) {
    $limit = max(1, min(100, (int)$limit)); // force integer and sensible bounds

    // New workflow schema: count only donations explicitly marked completed.
    $hasLifecycle = (int)$conn->query(
        "SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE()
           AND table_name = 'donations'
           AND column_name = 'lifecycle_status'"
    )->fetchColumn() > 0;

    if ($hasLifecycle) {
        $hasQuantity = (int)$conn->query(
            "SELECT COUNT(*) FROM information_schema.columns
             WHERE table_schema = DATABASE()
               AND table_name = 'donations'
               AND column_name IN ('quantity_unit', 'quantity_value')"
        )->fetchColumn() === 2;

        $mealExpression = $hasQuantity
            ? "COALESCE(SUM(CASE WHEN dn.quantity_unit = 'meals' THEN dn.quantity_value ELSE 0 END), 0)"
            : "0";

        $sql = "SELECT d.id, d.business_name, d.address, COUNT(dn.id) AS total_donations,
                       $mealExpression AS meals
                FROM donors d
                JOIN donations dn ON dn.donor_id = d.id AND dn.lifecycle_status = 'completed'
                GROUP BY d.id, d.business_name, d.address
                ORDER BY total_donations DESC, meals DESC, d.id ASC
                LIMIT $limit";
        return $conn->query($sql);
    }

    // Legacy schema fallback: a donation counts only when a reservation records pickup.
    // Older databases do not have reliable meal quantities, so show zero rather than inventing a number.
    $sql = "SELECT d.id, d.business_name, d.address,
                   COUNT(DISTINCT dn.id) AS total_donations, 0 AS meals
            FROM donors d
            JOIN donations dn ON dn.donor_id = d.id
            JOIN reservations r ON r.donation_id = dn.id AND r.status = 'picked_up'
            GROUP BY d.id, d.business_name, d.address
            ORDER BY total_donations DESC, d.id ASC
            LIMIT $limit";
    return $conn->query($sql);
}


// Get featured donor (top donor)
function getFeaturedDonor($conn) {
    $stmt = getTopDonors($conn, 1);
    return $stmt->fetch();
}

// Format date for display
function formatDate($datetime) {
    return date('M j, Y g:i A', strtotime($datetime));
}

// Sanitize output to prevent XSS
function sanitize($str) {
    return htmlspecialchars($str ?? '', ENT_QUOTES, 'UTF-8');
}

// Get dietary labels for a donation
function getDietaryLabels($donation) {
    $labels = [];
    if ($donation['is_vegetarian']) $labels[] = 'Vegetarian';
    if ($donation['is_vegan']) $labels[] = 'Vegan';
    if ($donation['is_Non_Veg']) $labels[] = 'Non_Veg';
    if ($donation['is_kosher']) $labels[] = 'Kosher';
    if ($donation['is_gluten_free']) $labels[] = 'Gluten-Free';
    if ($donation['contains_nuts']) $labels[] = 'Contains Nuts';
    if ($donation['contains_dairy']) $labels[] = 'Contains Dairy';
    return $labels;
}

// Build dietary filter SQL WHERE clause
function buildDietaryFilter($filters) {
    $conditions = [];
    $params = [];
    
    if (isset($filters['vegetarian']) && $filters['vegetarian']) {
        $conditions[] = "is_vegetarian = true";
    }
    if (isset($filters['vegan']) && $filters['vegan']) {
        $conditions[] = "is_vegan = true";
    }
    if (isset($filters['Non_Veg']) && $filters['Non_Veg']) {
        $conditions[] = "is_Non_Veg = true";
    }
    if (isset($filters['kosher']) && $filters['kosher']) {
        $conditions[] = "is_kosher = true";
    }
    if (isset($filters['gluten_free']) && $filters['gluten_free']) {
        $conditions[] = "is_gluten_free = true";
    }
    if (isset($filters['no_nuts']) && $filters['no_nuts']) {
        $conditions[] = "contains_nuts = false";
    }
    if (isset($filters['no_dairy']) && $filters['no_dairy']) {
        $conditions[] = "contains_dairy = false";
    }
    
    return [
        'where' => !empty($conditions) ? ' AND ' . implode(' AND ', $conditions) : '',
        'params' => $params
    ];
}

// Process recurring donations.
// Creates the next FUTURE occurrence of each expired recurring donation, at most once:
// before inserting, it checks whether that occurrence already exists, so reloading
// the admin dashboard no longer creates duplicates.
function processRecurringDonations($conn) {
    $sql = "SELECT * FROM donations
            WHERE is_recurring = true AND lifecycle_status IN ('expired', 'completed')
            AND recurrence_pattern IS NOT NULL";
    $rows = $conn->query($sql)->fetchAll();

    $existsStmt = $conn->prepare(
        "SELECT 1 FROM donations WHERE donor_id = ? AND description = ? AND pickup_start_time = ? LIMIT 1"
    );
    $insertStmt = $conn->prepare(
        "INSERT INTO donations (donor_id, description, pickup_instructions,
                pickup_start_time, pickup_end_time, status, quantity, is_vegetarian,
                is_vegan, is_Non_Veg, is_kosher, is_gluten_free, contains_nuts,
                contains_dairy, is_recurring, recurrence_pattern,
                food_category_id, quantity_value, quantity_unit, diet_type, storage_condition,
                prepared_at, expires_at)
         VALUES (?, ?, ?, ?, ?, 'pending', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );

    require_once __DIR__ . '/../src/Services/DonationWorkflow.php';
    foreach ($rows as $row) {
        $nextStart = calculateNextRecurrence($row['pickup_start_time'], $row['recurrence_pattern']);
        $nextEnd = calculateNextRecurrence($row['pickup_end_time'], $row['recurrence_pattern']);

        // Skip occurrences that are already over (e.g. nobody opened the dashboard for a week).
        $steps = 1;
        while ($nextStart && $nextEnd && strtotime($nextEnd) <= time() && $steps < 400) {
            $nextStart = calculateNextRecurrence($nextStart, $row['recurrence_pattern']);
            $nextEnd = calculateNextRecurrence($nextEnd, $row['recurrence_pattern']);
            $steps++;
        }
        if (!$nextStart || !$nextEnd || strtotime($nextEnd) <= time()) {
            continue;
        }

        $existsStmt->execute([$row['donor_id'], $row['description'], $nextStart]);
        if ($existsStmt->fetchColumn()) {
            continue;
        }

        $insertStmt->execute([
            $row['donor_id'], $row['description'], $row['pickup_instructions'],
            $nextStart, $nextEnd, $row['quantity'],
            $row['is_vegetarian'], $row['is_vegan'], $row['is_Non_Veg'],
            $row['is_kosher'], $row['is_gluten_free'], $row['contains_nuts'],
            $row['contains_dairy'], $row['is_recurring'], $row['recurrence_pattern'],
            $row['food_category_id'], $row['quantity_value'], $row['quantity_unit'],
            $row['diet_type'], $row['storage_condition'],
            // Preparation and food-safe-until times move by the same number of steps as the pickup window.
            $row['prepared_at'] ? shiftByRecurrence($row['prepared_at'], $row['recurrence_pattern'], $steps) : null,
            $row['expires_at'] ? shiftByRecurrence($row['expires_at'], $row['recurrence_pattern'], $steps) : null
        ]);
        DonationWorkflow::recordCreated($conn, (int)$conn->lastInsertId(), 'system', null);
    }
}

// Apply the recurrence step $steps times.
function shiftByRecurrence($datetime, $pattern, $steps) {
    for ($i = 0; $i < $steps && $datetime; $i++) {
        $datetime = calculateNextRecurrence($datetime, $pattern);
    }
    return $datetime;
}

// Calculate next recurrence date
function calculateNextRecurrence($datetime, $pattern) {
    $date = new DateTime($datetime);
    
    switch ($pattern) {
        case 'daily':
            $date->modify('+1 day');
            break;
        case 'weekly':
            $date->modify('+1 week');
            break;
        case 'biweekly':
            $date->modify('+2 weeks');
            break;
        case 'monthly':
            $date->modify('+1 month');
            break;
        default:
            return null;
    }
    
    return $date->format('Y-m-d H:i:s');
}

// Coloured badge for a donation's lifecycle state, using the existing .status styles.
function lifecycleBadge($state) {
    require_once __DIR__ . '/../src/Services/DonationWorkflow.php';
    $class = in_array($state, ['created'], true) ? 'pending'
           : (in_array($state, ['rejected', 'cancelled', 'expired'], true) ? 'expired' : 'available');
    return '<span class="status ' . $class . '">' . sanitize(DonationWorkflow::label($state)) . '</span>';
}
