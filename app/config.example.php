<?php
// Copy this file to config.php and fill in real values.
// config.php holds secrets: it is ignored by Git and must live OUTSIDE public_html.
return [
    'db' => [
        'host' => 'localhost',
        'port' => 3306,
        'name' => 'print_pos',
        'user' => 'pos_app',
        'pass' => 'CHANGE_ME',
    ],

    // true on the live site (HTTPS). false only for local development over http://localhost.
    'secure_cookies' => true,

    // Never true on the live site: it shows internal error details to users.
    'debug' => false,

    // Log out after this many minutes without activity.
    'session_idle_minutes' => 120,

    // Private folder for login sessions (recommended on shared hosting). null = PHP default.
    'session_path' => __DIR__ . '/sessions',

    'timezone' => 'Asia/Colombo',

    'log_file' => __DIR__ . '/logs/app.log',
];
