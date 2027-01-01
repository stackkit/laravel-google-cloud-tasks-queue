<?php

declare(strict_types=1);

namespace Tests\Support;

use Throwable;
use Illuminate\Queue\WorkerOptions;
use Stackkit\LaravelGoogleCloudTasksQueue\Worker;

class CustomWorker extends Worker
{
    protected function handleJobException($connectionName, $job, WorkerOptions $options, Throwable $e)
    {
        event(new JobOutput('CustomWorker:exception'));

        parent::handleJobException($connectionName, $job, $options, $e);
    }

    protected function markJobAsFailedIfWillExceedMaxExceptions($connectionName, $job, Throwable $e)
    {
        event(new JobOutput('CustomWorker:max-exceptions'));

        parent::markJobAsFailedIfWillExceedMaxExceptions($connectionName, $job, $e);
    }
}
