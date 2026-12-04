<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Contracts\Http\Kernel;

$app = require __DIR__.'/app.php';

$app->make(Kernel::class)->handle(Request::capture())->send();
