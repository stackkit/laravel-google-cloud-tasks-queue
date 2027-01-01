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
                ExpiringPauses::remove([$event->connection, $event->queue]);
            } else {
                ExpiringPauses::add($event->connection, $event->queue);
            }

            $queue->pause($event->queue);
        });

        $events->listen(QueueResumed::class, function (QueueResumed $event) {
            $queue = Queue::connection($event->connection);

            if (! $queue instanceof CloudTasksQueue) {
                return;
            }

            $queue->resume($event->queue);

            ExpiringPauses::forget([$event->connection, $event->queue]);
        });

        $events->listen('cache:clearing', fn () => ExpiringPauses::keepInMemory());
        $events->listen('cache:cleared', fn () => ExpiringPauses::putBack());

        $this->app->booted(function () {
            $this->callAfterResolving(Schedule::class, $this->scheduleResume(...));
        });
    }

    private function scheduleResume(Schedule $schedule): void
    {
        if (! $this->hasCloudTasksConnection()) {
            return;
        }

        $schedule->call(fn () => ExpiringPauses::resumeExpired())
            ->name('Resume Cloud Tasks queues after pauseFor')
            ->everyMinute();
    }

    private function hasCloudTasksConnection(): bool
    {
        return collect((array) config('queue.connections'))
            ->contains('driver', 'cloudtasks');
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
