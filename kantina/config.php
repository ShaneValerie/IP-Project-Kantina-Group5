<?php
/**
 * Kantina — default settings (good for local XAMPP).
 * Don't put real passwords or secrets here: copy config.sample.php to
 * config.local.php (ignored by Git) and override what you need there.
 */
return [
    'debug' => true,                        // show error details in API responses (set false on the live server)
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'kantina',
        'user' => 'root',
        'pass' => '',
    ],
    // Public base URL of the app. Empty = worked out from the request (fine on XAMPP).
    'urls' => ['kantina' => ''],

    // Login tokens (JWT, HS256)
    'jwt_secret' => 'dev-kantina-jwt-secret',
    'token_ttl_hours' => 168,

    // Ordering
    'service_fee' => 5,
    'pickup' => [
        'slot_minutes' => 15,
        'days_ahead' => 0,                  // 0 = pickup today only; 1 would add tomorrow
        'lead_minutes' => 10,               // earliest pickup = now + 10 minutes
        'capacity_items_per_stall' => 20,   // food items a stall can cook per 15-minute slot (a bigger order gets an empty slot)
        'unclaimed_after_minutes' => 30,    // a Ready order can be closed as "not picked up" this long after its pickup time
        'periods' => [
            ['name' => 'Morning',   'from' => '07:00', 'to' => '11:00'],
            ['name' => 'Lunch',     'from' => '11:00', 'to' => '13:00'],
            ['name' => 'Afternoon', 'from' => '13:00', 'to' => '19:00'],
        ],
    ],

    // Table reservations
    'reservations' => [
        // 7:30 AM to 5:30 PM, matching when the stalls are actually open (#103).
        'slots' => ['07:30', '08:00', '08:30', '09:00', '09:30', '10:00', '10:30', '11:00', '11:30', '12:00', '12:30', '13:00', '13:30', '14:00', '14:30', '15:00', '15:30', '16:00', '16:30', '17:00', '17:30'],
        'duration_minutes' => 45,
        'grace_minutes' => 10,              // no-shows are released 10 minutes after the start time
        'days_ahead' => 0,                  // same day only (#103)
        'max_per_day' => 2,                 // tables one student can reserve per day
        'reminder_minutes' => 30,           // reminder email this long before the table time
        'pickup_before_minutes' => 30,      // food for a table can be picked up from 30 minutes before the table time
        'pickup_after_minutes' => 15,       // ... until 15 minutes after it
    ],
    'term_start' => '2026-08-03',           // "orders this term" on the profile page

    // Email notifications (Brevo transactional email API). Empty key = emails are only logged.
    'email' => [
        'brevo_api_key' => '',
        'from_email' => '',
        'from_name' => 'Kantina',
    ],

    // "Sign in with Google" (Google Identity Services). Empty client_id = the Google button is hidden.
    'google' => [
        'client_id' => '',                  // from console.cloud.google.com → APIs & Services → Credentials
        'allowed_domain' => '',             // e.g. 'usc.edu.ph' to accept only school Google accounts ('' = any)
        'tokeninfo_url' => 'https://oauth2.googleapis.com/tokeninfo',   // Google's token check
    ],

    'request_log' => true,
];
