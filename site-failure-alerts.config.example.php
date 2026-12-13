<?php
/**
 * Copy to site-failure-alerts.config.php (same folder) and fill in what applies.
 * Every check is optional: leave a section empty and it is simply not run.
 */
return [
    // Who gets the alerts.
    'recipients' => 'ops@your-agency.com, owner@client.com',
    'from'       => 'alerts@client.com',

    // Send alerts through SMTP instead of PHP mail() (recommended: if the site's mail breaks,
    // the alert should not break with it). Leave null to use mail().
    'smtp' => null,
    // 'smtp' => ['host' => 'smtp.example.com', 'port' => 587, 'user' => '...', 'pass' => '...', 'secure' => 'tls'],

    // Pages that must open: 200, not blank, and (optionally) still showing a piece of text.
    'pages' => [
        'https://client.com/'          => '',
        'https://client.com/checkout'  => 'Place order',
    ],

    // Your own scheduled jobs: each one ends with
    //   php /path/to/site-failure-alerts.php beat nightly-import
    // and here you say how many hours may pass between two beats.
    'jobs' => [
        'nightly-import' => 26,
        'queue-worker'   => 0.5,
    ],

    // The database must answer; and (optionally) something must keep happening in it.
    // Each query returns ONE value: the time of the latest row (a date or a unix time).
    'database' => null,
    // 'database' => ['dsn' => 'mysql:host=127.0.0.1;dbname=shop;charset=utf8mb4', 'user' => 'readonly', 'pass' => '...'],
    'activity' => [
        // 'orders'       => ['sql' => 'SELECT MAX(created_at) FROM orders', 'hours' => 24],
        // 'contact form' => ['sql' => 'SELECT MAX(created_at) FROM contact_messages', 'hours' => 72],
    ],

    // PHP error logs to watch for new fatal errors (only new lines are read, only counted).
    'error_logs' => [
        // '/var/log/php8.3-fpm.log',
        // __DIR__ . '/../storage/logs/php_errors.log',
    ],
    'fatal_24h' => 1,

    // The site's outgoing mail server must answer (connects and reads the greeting; logs in to nothing).
    'smtp_probe' => null,
    // 'smtp_probe' => ['host' => 'smtp.example.com', 'port' => 587],

    // When this file is included by the site, a page visit runs the checks if cron has not
    // for this many minutes (0 = off).
    'web_fallback_minutes' => 30,
];
