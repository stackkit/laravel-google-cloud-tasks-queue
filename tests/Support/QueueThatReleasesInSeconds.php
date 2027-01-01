<?php

declare(strict_types=1);

namespace Tests\Support;

use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksJob;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksQueue;

class QueueThatReleasesInSeconds extends CloudTasksQueue
{
    public function release(CloudTasksJob $job, int $delay = 0): void
    {
        parent::release($job, $delay);
    }
}
