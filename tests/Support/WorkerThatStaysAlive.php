<?php

declare(strict_types=1);

namespace Tests\Support;

use Stackkit\LaravelGoogleCloudTasksQueue\Worker;

class WorkerThatStaysAlive extends Worker
{
    public bool $exitedSuccessfully = false;

    protected function exitSuccessfully(): void
    {
        $this->exitedSuccessfully = true;
    }
}
