<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;

$app = require __DIR__.'/app.php';

exit($app->make(Kernel::class)->call('cloud-tasks:work-job'));
