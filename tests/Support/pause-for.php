<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Queue;

require __DIR__.'/Timeout/app.php';

config([
    'cache.default' => 'file',
    'cache.stores.file.path' => getenv('CACHE_PATH'),
]);

$secondsToWait = (float) getenv('START_AT') - microtime(true);

usleep((int) max(0, $secondsToWait * 1_000_000));

Queue::pauseFor('my-cloudtasks-connection', $argv[1], 60);
