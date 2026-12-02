<?php
/**
 * Copy this file to config.local.php and fill in your values.
 * Only the settings you put here override config.php.
 * Or generate it with a new random secret: php tools/make-config.php
 */
return [
    'debug' => false,
    'db' => [
        'host' => 'localhost',
        'port' => 3306,
        'name' => 'kantina',
        'user' => 'your_db_user',
        'pass' => 'your_db_password',
    ],
    'urls' => [
        'kantina' => 'https://kantina.example.edu.ph',
    ],
    'jwt_secret' => 'paste-a-long-random-secret-here',
    'email' => [
        'brevo_api_key' => '',              // from brevo.com → SMTP & API → API keys
        'from_email' => 'your-verified-sender@example.com',
        'from_name' => 'Kantina',
    ],
    'google' => [
        'client_id' => '',                  // "Sign in with Google": the OAuth Client ID (….apps.googleusercontent.com)
        'allowed_domain' => '',             // 'usc.edu.ph' = only school accounts
    ],
];
