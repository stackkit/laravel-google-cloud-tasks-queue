<?php

declare(strict_types=1);

namespace Stackkit\LaravelGoogleCloudTasksQueue;

use Exception;

class ConnectionNotConfigured extends Exception
{
    public function __construct(string $connection)
    {
        parent::__construct(
            "Queue connection [$connection] is not configured. The task runs on the next one."
        );
    }
}
