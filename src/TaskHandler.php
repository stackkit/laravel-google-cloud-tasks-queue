<?php

declare(strict_types=1);

namespace Stackkit\LaravelGoogleCloudTasksQueue;

use Exception;
use Throwable;
use Illuminate\Container\Container;
use Illuminate\Queue\WorkerOptions;
use Google\Cloud\Tasks\V2\Client\CloudTasksClient;
use Stackkit\LaravelGoogleCloudTasksQueue\Events\TaskIncoming;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * @phpstan-import-type QueueConfig from CloudTasksConnector
 */
class TaskHandler
{
    /**
     * @var QueueConfig
     */
    private array $config;

    public function __construct(private readonly CloudTasksClient $client)
    {
        //
    }

    public function handle(?string $task = null): void
    {
        $task = $this->incomingTask($task);

        $this->announce($task);

        abort_unless($this->exists($task), 404);

        /** @var QueueConfig $config */
        $config = config('queue.connections.'.$task->connection());

        $this->config = $config;

        // We want to catch any errors so we have more fine-grained control over
        // how tasks are retried. Cloud Tasks will retry the task if a 5xx status
        // is returned. Because we manually manage retries by releasing jobs,
        // we never want to return a 5xx status as that will result in duplicate
        // job attempts.
        rescue(fn () => $this->run($task));
    }

    private function incomingTask(?string $task): IncomingTask
    {
        try {
            return IncomingTask::fromJson($task ?: request()->getContent());
        } catch (Exception $e) {
            abort(422, $e->getMessage());
        }
    }

    private function announce(IncomingTask $task): void
    {
        try {
            event(new TaskIncoming($task));
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function exists(IncomingTask $task): bool
    {
        return $task->hasValidTaskName()
            && CloudTasksApi::exists($task->fullyQualifiedTaskName());
    }

    private function run(IncomingTask $task): void
    {
        $queue = tap(new CloudTasksQueue($this->config, $this->client))->setConnectionName($task->connection());

        $job = new CloudTasksJob(
            container: Container::getInstance(),
            driver: $queue,
            job: $task->toArray(),
            connectionName: $task->connection(),
            queue: $task->queue(),
        );

        $job->setAttempts($job->attempts() + 1);

        /** @var Worker $worker */
        $worker = app('cloud-tasks.worker');

        $worker->process(
            connectionName: $job->getConnectionName(),
            job: $job,
            options: CloudTasksQueue::getWorkerOptionsCallback() ? (CloudTasksQueue::getWorkerOptionsCallback())($task) : $this->getWorkerOptions()
        );
    }

    public function getWorkerOptions(): WorkerOptions
    {
        $options = new WorkerOptions;

        if (isset($this->config['backoff'])) {
            $options->backoff = $this->config['backoff'];
        }

        return $options;
    }
}
