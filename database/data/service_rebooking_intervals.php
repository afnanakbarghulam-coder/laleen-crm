<?php

/**
 * Master Beauty Planner rebooking interval & exclusion catalog for all 154 salon services
 * (service IDs 6..123 and 125..160).
 *
 * Each entry defines:
 *   - 'rebooking_interval_days': int (1..730) for recurring services, or null when excluded
 *   - 'exclude_from_beauty_planner': bool (true for one-off / event / removal services)
 *
 * Sync cleanly via:
 *   php artisan services:sync-intervals          (dry-run preview)
 *   php artisan services:sync-intervals --apply  (write unconfigured services)
 */

$buckets = [
    // 14 days (15 services)
    14 => [21, 23, 24, 25, 26, 105, 106, 112, 115, 116, 121, 132, 133, 141, 146],

    // 21 days (26 services)
    21 => [6, 7, 8, 9, 12, 13, 14, 22, 27, 28, 29, 30, 31, 93, 107, 108, 109, 110, 111, 114, 119, 120, 122, 140, 155, 156],

    // 30 days (46 services)
    30 => [
        10, 11, 15, 16, 17, 18, 19, 20,
        32, 33, 34, 35, 36, 37, 38, 39, 40, 41, 42, 43, 44, 45, 46, 47, 48, 49,
        51, 52, 53, 57,
        79, 80, 81, 89, 90, 91, 94, 98,
        136, 137, 139, 143, 144, 145, 157, 160,
    ],

    // 45 days (14 services)
    45 => [54, 55, 56, 82, 83, 84, 100, 117, 134, 142, 147, 148, 149, 150],

    // 60 days (14 services)
    60 => [85, 86, 87, 88, 125, 126, 127, 128, 129, 135, 151, 152, 153, 154],

    // 90 days (16 services)
    90 => [64, 65, 66, 67, 68, 69, 70, 71, 72, 73, 74, 75, 76, 77, 78, 92],
];

// Excluded one-off / event / removal services (23 services)
$excludedIds = [
    50, 58, 59, 60, 61, 62, 63,
    95, 96, 97, 99, 101, 102, 103, 104,
    113, 118, 123, 130, 131, 138, 158, 159,
];

$services = [];

foreach ($buckets as $days => $ids) {
    foreach ($ids as $id) {
        $services[(int) $id] = [
            'rebooking_interval_days' => (int) $days,
            'exclude_from_beauty_planner' => false,
        ];
    }
}

foreach ($excludedIds as $id) {
    $services[(int) $id] = [
        'rebooking_interval_days' => null,
        'exclude_from_beauty_planner' => true,
    ];
}

ksort($services);

return $services;
