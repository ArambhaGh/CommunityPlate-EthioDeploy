<?php
// Each entry: [description, SQL that returns the OFFENDING rows]. Any row returned stops the migration
// before it changes anything. Fix the listed rows by hand, then re-run.
return [
    [
        'donors whose coordinates are out of range or only half filled in (latitude without longitude, or the reverse)',
        "SELECT id, business_name, latitude, longitude FROM donors
          WHERE (latitude IS NULL) <> (longitude IS NULL)
             OR latitude < -90 OR latitude > 90
             OR longitude < -180 OR longitude > 180
          LIMIT 20",
    ],
];
