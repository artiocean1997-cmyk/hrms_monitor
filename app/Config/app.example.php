<?php

$env = is_file(__DIR__ . '/env.php') ? require __DIR__ . '/env.php' : [];

return [
    'name'       => 'AONExperts',
    'company'    => 'AONExperts',
    'tagline'    => 'Be seen, get connected',
    'url'        => $env['url'] ?? 'http://localhost/newhrms/',
    'public_url' => $env['public_url'] ?? 'http://localhost/newhrms/',
    'timezone'   => 'Asia/Kolkata',
    'debug'      => $env['debug'] ?? false,
    'key'        => $env['key'] ?? 'change-this-to-a-long-random-secret',
    'db_sync_token' => $env['db_sync_token'] ?? 'change-this-db-sync-token',
    'session'    => 'ocean_hrms_session',
    'upload_max' => 5 * 1024 * 1024,
    'allowed_mimes' => [
        'image/jpeg', 'image/png', 'image/webp', 'image/gif',
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    ],
    'brand' => [
        'primary'     => '#F5A01B',
        'primary_deep'=> '#d4890f',
        'primary_soft'=> '#fff4e5',
        'ink'         => '#211F23',
        'logo'        => 'assets/uploads/logo/company-default-logo.png',
    ],
];
