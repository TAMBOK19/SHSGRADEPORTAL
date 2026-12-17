<?php
/**
 * ZPPSU SHS Portal - PHP backend configuration
 * ------------------------------------------------
 * Edit this file after uploading to InfinityFree / freehosting.com.
 * Values here can also be overridden with real environment variables
 * (see Config.php for the supported variable names).
 */
return [
    // 'production' enables all fail-closed security checks.
    'env' => 'production',

    // MySQL database credentials from your hosting control panel.
    'db' => [
        'host' => 'sqlXXX.infinityfree.com',
        'port' => 3306,
        'name' => 'if0_XXXXXXX_zppsu_shs',
        'user' => 'if0_XXXXXXX',
        'password' => 'YOUR_DATABASE_PASSWORD',
        'charset' => 'utf8mb4',
    ],

    // REQUIRED in production: long random string used to sign login tokens.
    // Generate one locally (e.g. 64 random hex characters) and keep it private.
    'jwt_secret' => '',

    // Comma-separated exact origins allowed to call the API from another site.
    // Leave empty when the frontend and API are served from the same domain.
    'cors_origins' => '',

    // Public self-service registration (students/parents) is disabled unless true.
    'allow_public_registration' => false,

    // First administrator account: created ONLY when the users table is empty.
    // Must be at least 12 characters. Required on the very first run in production.
    'admin_initial_password' => '',
    'admin_initial_username' => 'admin',
    'admin_initial_email' => 'admin@zppsu.edu.ph',
    'admin_initial_full_name' => 'System Administrator',

    // Optional demo data seeder (tools/seed.php). Keep disabled on real deployments.
    'enable_demo_seed' => false,
    'allow_demo_seed_in_production' => false,
    'demo_admin_password' => '',
    'demo_teacher_password' => '',

    // Number of trusted reverse-proxy hops in front of PHP (0-5).
    'trust_proxy_hops' => 0,

    // Optional shared secret required to run tools/seed.php from a browser.
    'setup_key' => '',
];
