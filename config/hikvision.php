<?php

return [
    'poll_interval_minutes' => (int) env('HIKVISION_POLL_INTERVAL', 5),

    'webhook_secret' => env('HIKVISION_WEBHOOK_SECRET'),

    /*
    | Explicit cloud API root for office bridge / webhooks (optional).
    | Example (Hilburn): https://apihilburn.insourceit.cc
    | When empty, HikvisionDevice::publicApiBase() uses the current request host, then APP_URL.
    */
    'public_api_url' => env('HIKVISION_PUBLIC_API_URL'),

    /*
    | Force modes (Solar parity):
    | HIKVISION_LAN_MODE=1          — always attempt direct ISAPI
    | HIKVISION_FORCE_CLOUD_BRIDGE=1 — never call LAN; use office bridge only
    */
    'force_lan_mode' => env('HIKVISION_LAN_MODE', false),
    'force_cloud_bridge' => env('HIKVISION_FORCE_CLOUD_BRIDGE', false),

    'attendance_minor_codes' => [
        1,   // legal card
        38,  // fingerprint verify pass (DS-K1T320)
        39,  // fingerprint + card pass
        75,  // face verify pass
        76,  // face + card pass
        77,  // face + fingerprint pass
    ],

    'access_major_code' => 5,

    /*
    | AcsEvent query combinations used by Sync (Solar DS-K1T320 working set)
    */
    'acs_event_queries' => [
        ['major' => 5, 'minor' => 38],
        ['major' => 5, 'minor' => 1],
        ['major' => 5, 'minor' => 75],
        ['major' => 5, 'minor' => 76],
        ['major' => 0, 'minor' => 0],
    ],

    /*
    | Safety ceiling for AcsEvent paging. This is not a month cap: hitting it
    | fails the sync instead of returning a short range as success.
    | 20000 pages × 30 rows is far beyond one month of attendance.
    */
    'acs_safety_pages' => (int) env('HIKVISION_ACS_SAFETY_PAGES', 20000),

    'http_host_id' => (int) env('HIKVISION_HTTP_HOST_ID', 1),
];
