<?php
// Small reusable input checks shared by forms.

function post_string($key, $maxLength = 255)
{
    $value = $_POST[$key] ?? '';
    return is_string($value) ? trim($value) : '';
}

function is_valid_email($email)
{
    return strlen($email) <= 255 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

// Returns [latitude|null, longitude|null, error|null]. Both blank is allowed; one without the other is not.
function parse_coordinates($rawLat, $rawLng)
{
    $rawLat = trim((string)$rawLat);
    $rawLng = trim((string)$rawLng);

    if ($rawLat === '' && $rawLng === '') {
        return [null, null, null];
    }
    if ($rawLat === '' || $rawLng === '') {
        return [null, null, 'Please provide both latitude and longitude, or leave both blank.'];
    }
    if (!is_numeric($rawLat) || !is_numeric($rawLng)) {
        return [null, null, 'Latitude and longitude must be numbers.'];
    }

    $lat = (float)$rawLat;
    $lng = (float)$rawLng;
    if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
        return [null, null, 'Coordinates are out of range (latitude -90 to 90, longitude -180 to 180).'];
    }
    return [$lat, $lng, null];
}

// Parses a datetime-local value into 'Y-m-d H:i:s', or null if it is not a real date.
function parse_datetime_input($value)
{
    if (!is_string($value) || trim($value) === '') {
        return null;
    }
    $ts = strtotime($value);
    return $ts === false ? null : date('Y-m-d H:i:s', $ts);
}
