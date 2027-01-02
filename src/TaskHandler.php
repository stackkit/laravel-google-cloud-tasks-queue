<?php

declare(strict_types=1);

namespace Stackkit\LaravelGoogleCloudTasksQueue;

use Exception;
use Throwable;
use Illuminate\Container\Container;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Google\Cloud\Tasks\V2\Client\CloudTasksClient;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Exceptions\HttpResponseException;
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

        // The app can set a callback for these options, and that callback can throw. We
        // run it before the rescue below, so Google gets a 500 and delivers the task
        // again. In that rescue we answer 200, and the job would be gone for good.
        $options = $this->workerOptionsFor($task);

        // We want to catch any errors so we have more fine-grained control over
        // how tasks are retried. Cloud Tasks will retry the task if a 5xx status
        // is returned. Because we manually manage retries by releasing jobs,
        // we never want to return a 5xx status as that will result in duplicate
        // job attempts.
        rescue(fn () => $this->run($task, $options));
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
        } catch (HttpExceptionInterface|HttpResponseException|AuthorizationException $e) {
            // A listener may guard the handler with a gate or an abort, so we let
            // these errors stop the job. Laravel renders an authorization error
            // as a 403, or with the status that its gate response asked for.
            throw $e;
        } catch (AuthenticationException $e) {
            // Laravel would redirect a guest to a login route, which a task handler
            // does not have. We answer a plain 401 instead, so Cloud Tasks sees
            // the auth error and retries the task, as it does after an abort.
            abort(401, $e->getMessage());
        } catch (Throwable $e) {
            $this->reportOrLog($e);
        }
    }

    private function reportOrLog(Throwable $e): void
    {
        if (app(ExceptionHandler::class)->shouldReport($e)) {
            report($e);

            return;
        }

        logger()->error($e->getMessage(), ['exception' => $e]);
    }

    private function exists(IncomingTask $task): bool
    {
        return $task->hasValidTaskName()
            && CloudTasksApi::exists($task->fullyQualifiedTaskName());
    }

    private function run(IncomingTask $task, WorkerOptions $options): void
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
            options: $options,
        );
    }

    private function workerOptionsFor(IncomingTask $task): WorkerOptions
    {
        $callback = CloudTasksQueue::getWorkerOptionsCallback();

        if ($callback) {
            return $callback($task);
        }

        return $this->getWorkerOptions();
    }

    public function getWorkerOptions(): WorkerOptions
    {
        return QueueWorkerOptions::fromConfig($this->config);
    }
}
