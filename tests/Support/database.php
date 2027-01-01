<?php

declare(strict_types=1);

return [
    'driver' => env('DB_DRIVER', 'mysql'),
    'host' => env('DB_HOST', 'mysql'),
    'port' => env('DB_PORT', env('DB_DRIVER') === 'mysql' ? 3307 : 5432),
    'database' => env('DB_DATABASE', 'cloudtasks'),
    'username' => 'cloudtasks',
    'password' => 'cloudtasks',
    'prefix' => '',
];
