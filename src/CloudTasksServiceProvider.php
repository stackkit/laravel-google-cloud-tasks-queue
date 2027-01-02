<?php

declare(strict_types=1);

namespace Stackkit\LaravelGoogleCloudTasksQueue;

use Illuminate\Routing\Router;
use Illuminate\Events\Dispatcher;
use Illuminate\Queue\QueueManager;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Queue;
use Illuminate\Foundation\Application;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\QueuePaused;
use Illuminate\Queue\Events\QueueResumed;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Google\Cloud\Tasks\V2\Client\CloudTasksClient;
use Stackkit\LaravelGoogleCloudTasksQueue\Events\JobReleased;
use Illuminate\Support\ServiceProvider as LaravelServiceProvider;
use Stackkit\LaravelGoogleCloudTasksQueue\Commands\WorkCloudRunJob;

class CloudTasksServiceProvider extends LaravelServiceProvider
{
    public function boot(): void
    {
        $this->registerClient();
        $this->registerFatalErrorHandler();
        $this->registerConnector();
        $this->registerConfig();
        $this->registerRoutes();
        $this->registerEvents();
        $this->registerPauseEvents();
        $this->registerCommands();
    }

    private function registerClient(): void
    {
        $this->app->singleton(CloudTasksClient::class, function () {
            return new CloudTasksClient(config()->array('cloud-tasks.client_options', []));
        });

        $this->app->singleton('cloud-tasks.worker', function (Application $app) {
            return new Worker(
                $app['queue'],
                $app['events'],
                $app[ExceptionHandler::class],
                fn () => $app->isDownForMaintenance(),
            );
        });

        $this->app->bind('cloud-tasks-api', CloudTasksApiConcrete::class);
    }

    private function registerFatalErrorHandler(): void
    {
        // Laravel asks for the exception handler when PHP stops during a job, such as after
        // a timeout. Our worker looks for that and puts the app's handler in our own, so
        // the job is still failed or released also if the app blocks the error report.
        $this->app->beforeResolving(ExceptionHandler::class, function (string $abstract, array $parameters, Container $app) {
            if (! app()->resolved('cloud-tasks.worker')) {
                return;
            }

            /** @var Worker $worker */
            $worker = app('cloud-tasks.worker');

            $worker->handleFatalErrorsOf($app);
        });
    }

    private function registerConnector(): void
    {
        with(resolve('queue'), function (QueueManager $queue) {
            $queue->addConnector('cloudtasks', function () {
                return new CloudTasksConnector;
            });
        });
    }

    private function registerConfig(): void
    {
        $this->publishes([
            __DIR__.'/../config/cloud-tasks.php' => config_path('cloud-tasks.php'),
        ], ['cloud-tasks']);

        $this->mergeConfigFrom(__DIR__.'/../config/cloud-tasks.php', 'cloud-tasks');
    }

    private function registerRoutes(): void
    {
        if (config('cloud-tasks.disable_task_handler')) {
            return;
        }

        with(resolve('router'), function (Router $router) {
            $router->post(config()->string('cloud-tasks.uri'), [TaskHandler::class, 'handle'])
                ->name('cloud-tasks.handle-task');
        });
    }

    private function registerEvents(): void
    {
        /** @var Dispatcher $events */
        $events = app('events');

        $events->listen(JobFailed::class, function (JobFailed $event) {
            if (! $event->job instanceof CloudTasksJob) {
                return;
            }

            // Laravel saves this payload in the failed_jobs table, and queue:retry later sends it to
            // Google again. That retry must start counting at 0, but JobFailed listeners that run
            // after this one must see the real numbers. That is why we reset a copy of the job.
            $retryable = clone $event->job;
            $retryable->setAttempts(0);
            $retryable->setExceptions(0);

            app('queue.failer')->log(
                $event->job->getConnectionName(),
                $event->job->getQueue(),
                $retryable->getRawBody(),
                $event->exception,
            );
        });

        $events->listen(JobExceptionOccurred::class, function (JobExceptionOccurred $event) {
            if (! $event->job instanceof CloudTasksJob) {
                return;
            }

            $event->job->job['internal']['errored'] = true;
        });

        $events->listen(JobFailed::class, function ($event) {
            if (! $event->job instanceof CloudTasksJob) {
                return;
            }
        });

        $events->listen(JobReleased::class, function (JobReleased $event) {
            if (! $event->job instanceof CloudTasksJob) {
                return;
            }
        });
    }

    private function registerPauseEvents(): void
    {
        if (! class_exists(QueuePaused::class)) {
            return;
        }

        /** @var Dispatcher $events */
        $events = app('events');

        $events->listen(QueuePaused::class, function (QueuePaused $event) {
            $queue = Queue::connection($event->connection);

            if (! $queue instanceof CloudTasksQueue) {
                return;
            }

            if ($event->ttl === null) {
                // Someone paused this queue without an end time, so the scheduler must
                // not resume it. When the cache fails we only report that error and
                // go on, because the queue must be paused at Google all the same.
                rescue(fn () => ExpiringPauses::remove([$event->connection, $event->queue]));
            } else {
                // Google cannot end a pause by itself, so our scheduler task has to resume
                // the queue. We save the queue on the list of that task before we pause
                // it, because after a crash in between nobody would resume the queue.
                ExpiringPauses::add($event->connection, $event->queue);
            }

            $queue->pause($event->queue);

            // Someone can call Queue::resume() while Google is busy with this pause. The pause
            // then lands last, and the queue would stay paused at Google while Laravel says
            // that it is running. So we ask Laravel again and resume the queue if needed.
            if (ExpiringPauses::isPaused([$event->connection, $event->queue])) {
                return;
            }

            $queue->resume($event->queue);
        });

        $events->listen(QueueResumed::class, function (QueueResumed $event) {
            $queue = Queue::connection($event->connection);

            if (! $queue instanceof CloudTasksQueue) {
                return;
            }

            $queue->resume($event->queue);

            // We take the queue off the scheduler's list only after Google resumed
            // it. If Google gives an error, the line above throws and the queue
            // stays on the list, so the scheduler will still resume it later.
            rescue(fn () => ExpiringPauses::forget([$event->connection, $event->queue]));
        });

        // The list of queues that the scheduler must resume is in the cache, so cache:clear
        // deletes it as well. A queue paused with pauseFor() then stays paused at Google
        // forever. We keep the list in memory and write it back right after the clear.
        $events->listen('cache:clearing', fn () => ExpiringPauses::keepInMemory());
        $events->listen('cache:cleared', fn () => ExpiringPauses::putBack());

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->call(fn () => ExpiringPauses::resumeExpired())
                ->name('Resume Cloud Tasks queues after pauseFor')
                ->everyMinute();
        });
    }

    private function registerCommands(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                WorkCloudRunJob::class,
            ]);
        }
    }
}
