<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;
use Google\Cloud\Tasks\V2\Task;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksApiFake;

class FlakyCloudTasksApi extends CloudTasksApiFake
{
    public bool $failing = false;

    public function createTask(string $queueName, Task $task): Task
    {
        if ($this->failing) {
            throw new RuntimeException('RESOURCE_EXHAUSTED: quota');
        }

        return parent::createTask($queueName, $task);
    }
}
