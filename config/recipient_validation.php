<?php
require_once __DIR__ . '/validation.php';

const RECIPIENT_DIET_REQUIREMENTS = [
    'any' => 'No restriction',
    'vegetarian' => 'Vegetarian only (vegetarian and vegan food)',
    'vegan' => 'Vegan only',
];

/**
 * Validates an organisation profile (registration and profile edit share this).
 * $input is a string-keyed array such as $_POST. Returns [cleanData, errors]; cleanData is only trustworthy when errors is empty.
 * Pure function (no database, no globals), so it is covered by tests/unit.
 */
function validate_recipient_profile(array $input, array $validCategoryIds)
{
    $errors = [];
    $get = function ($key) use ($input) {
        $value = $input[$key] ?? '';
        return is_string($value) ? trim($value) : '';
    };

    $data = [
        'organization_name' => $get('organization_name'),
        'phone' => $get('phone'),
        'address' => $get('address'),
        'latitude' => null,
        'longitude' => null,
        'capacity_meals' => 0,
        'max_radius_km' => 15.0,
        'diet_requirement' => 'any',
        'requires_nut_free' => !empty($input['requires_nut_free']) ? 1 : 0,
        'requires_dairy_free' => !empty($input['requires_dairy_free']) ? 1 : 0,
        'preferred_category_id' => null,
    ];

    if ($data['organization_name'] === '') {
        $errors[] = 'Please enter the organisation name.';
    } elseif (strlen($data['organization_name']) > 255) {
        $errors[] = 'The organisation name is too long.';
    }

    if ($data['phone'] !== '' && !preg_match('/^[0-9+\-\s()]{7,20}$/', $data['phone'])) {
        $errors[] = 'Please enter a valid phone number.';
    }

    if ($data['address'] === '') {
        $errors[] = 'Please enter the address.';
    } elseif (strlen($data['address']) > 1000) {
        $errors[] = 'The address is too long.';
    }

    // Location is mandatory for organisations: without it they cannot be ranked by distance.
    if ($get('latitude') === '' && $get('longitude') === '') {
        $errors[] = 'Please mark the organisation\'s location on the map.';
    } else {
        [$lat, $lng, $coordinateError] = parse_coordinates($get('latitude'), $get('longitude'));
        if ($coordinateError !== null) {
            $errors[] = $coordinateError;
        } else {
            $data['latitude'] = $lat;
            $data['longitude'] = $lng;
        }
    }

    $capacity = $get('capacity_meals');
    if (!preg_match('/^\d{1,7}$/', $capacity) || (int)$capacity < 1 || (int)$capacity > 1000000) {
        $errors[] = 'Capacity must be a whole number of meals between 1 and 1,000,000.';
    } else {
        $data['capacity_meals'] = (int)$capacity;
    }

    $radius = $get('max_radius_km');
    if ($radius !== '') {
        if (!is_numeric($radius) || (float)$radius <= 0 || (float)$radius > 200) {
            $errors[] = 'Maximum pickup distance must be more than 0 and at most 200 km.';
        } else {
            $data['max_radius_km'] = round((float)$radius, 1);
        }
    }

    $diet = $get('diet_requirement');
    if ($diet !== '') {
        if (!isset(RECIPIENT_DIET_REQUIREMENTS[$diet])) {
            $errors[] = 'Please choose a valid dietary requirement.';
        } else {
            $data['diet_requirement'] = $diet;
        }
    }

    $category = $get('preferred_category_id');
    if ($category !== '') {
        if (!ctype_digit($category) || !in_array((int)$category, $validCategoryIds, true)) {
            $errors[] = 'Please choose a valid preferred food category.';
        } else {
            $data['preferred_category_id'] = (int)$category;
        }
    }

    return [$data, $errors];
}
