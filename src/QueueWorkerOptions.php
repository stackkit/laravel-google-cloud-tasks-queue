<?php

declare(strict_types=1);

namespace Stackkit\LaravelGoogleCloudTasksQueue;

use Illuminate\Queue\WorkerOptions;

/**
 * @phpstan-import-type QueueConfig from CloudTasksConnector
 */
class QueueWorkerOptions
{
    /**
     * @param  QueueConfig  $config
     */
    public static function fromConfig(array $config): WorkerOptions
    {
        $options = new WorkerOptions;

        if (isset($config['backoff'])) {
            $options->backoff = implode(',', (array) $config['backoff']);
        }

        return $options;
    }
}
