<?php

declare(strict_types=1);

namespace Stackkit\LaravelGoogleCloudTasksQueue;

use Throwable;

use function Safe\ini_set;
use function Safe\set_time_limit;

use Illuminate\Support\Facades\DB;
use Illuminate\Container\Container;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Queue\Worker as LaravelWorker;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Illuminate\Foundation\Bootstrap\HandleExceptions;

/**
 * Custom worker class to handle specific requirements for Google Cloud Tasks.
 *
 * This class modifies the behavior of the Laravel queue worker to better
 * integrate with Google Cloud Tasks, particularly focusing on job timeout
 * handling and graceful shutdowns to avoid interrupting the HTTP lifecycle.
 *
 * Firstly, normally job timeouts are handled using the pcntl extension. Since we
 * are running in an HTTP environment, we can't use those functions. An alternative
 * method is using set_time_limit and when PHP throws the fatal 'Maximum execution time exceeded' error,
 * we will handle the job error like how Laravel would if the pcntl alarm had gone off.
 */
class Worker extends LaravelWorker
{
    private const RESERVED_MEMORY_IN_BYTES = 4 * 1024 * 1024;

    private ?CloudTasksJob $job = null;

    private WorkerOptions $options;

    private bool $listensForFatalErrors = false;

    private bool $handlesFatalErrors = false;

    public function process($connectionName, $job, WorkerOptions $options): void
    {
        assert($job instanceof CloudTasksJob);

        set_time_limit(max($this->timeoutForJob($job, $options), 0));

        $this->listenForFatalErrors();
        $this->reserveMemoryForFatalErrors();

        [$this->job, $this->options] = [$job, $options];

        try {
            parent::process($connectionName, $job, $options);
        } finally {
            $this->job = null;
        }
    }

    protected function handleJobException($connectionName, $job, WorkerOptions $options, Throwable $e)
    {
        assert($job instanceof CloudTasksJob);

        $job->throwWhenReleaseFails();

        try {
            parent::handleJobException($connectionName, $job, $options, $e);
        } catch (CouldNotReleaseJob) {
            throw $e;
        }
    }

    private function listenForFatalErrors(): void
    {
        if ($this->listensForFatalErrors) {
            return;
        }

        $this->listensForFatalErrors = true;

        if ($this->exceptions instanceof Handler) {
            $this->exceptions->reportable(fn (FatalError $error) => $this->onFatalError($error));
        }
    }

    /**
     * @internal
     */
    public function handleFatalErrorsOf(Container $app): void
    {
        // Laravel also asks for the exception handler in many normal cases, such
        // as for a job that throws. We only step in when a job is running and
        // PHP itself died, because Laravel handles all other errors itself.
        if (! $this->job) {
            return;
        }

        if ($this->handlesFatalErrors) {
            return;
        }

        if (! $this->phpDied()) {
            return;
        }

        $this->handlesFatalErrors = true;
        $this->liftLimits();

        $app->extend(
            ExceptionHandler::class,
            fn (ExceptionHandler $handler) => new FatalErrorHandler($handler, $this->onFatalError(...)),
        );
    }

    private function phpDied(): bool
    {
        return in_array(
            error_get_last()['type'] ?? null,
            [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_PARSE],
            true,
        );
    }

    private function liftLimits(): void
    {
        // PHP crashed, often because the job used all its time or memory. We need
        // more of both to fail or release the job, so we take the limits away.
        // Otherwise PHP crashes again here, and nobody knows the job failed.
        rescue(fn () => ini_set('memory_limit', '-1'), report: false);
        set_time_limit(0);
    }

    private function reserveMemoryForFatalErrors(): void
    {
        HandleExceptions::$reservedMemory = str_repeat('x', self::RESERVED_MEMORY_IN_BYTES);
    }

    private function onFatalError(FatalError $error): ?bool
    {
        $job = $this->job;

        if (! $job) {
            return null;
        }

        // One crash can reach this method twice: from our own FatalErrorHandler and
        // from the error report of the app. We forget the job the first time, so
        // the second call does nothing and that job is not released two times.
        $this->job = null;

        $this->rollBackOpenTransactions();

        if ($this->isTimeout($error)) {
            rescue(fn () => $this->onJobTimedOut($job, $this->options));
        } else {
            $this->onJobCrashed($job, $this->options, $error);
        }

        $this->exitSuccessfully();

        return false;
    }

    private function rollBackOpenTransactions(): void
    {
        // The crash stopped the job halfway, so its database transaction can be open.
        // We roll it back. Otherwise the row that we add to failed_jobs is part of
        // that same transaction, and would be lost with it as soon as PHP exits.
        foreach (DB::getConnections() as $connection) {
            rescue(fn () => $connection->rollBack(0));
        }
    }

    private function isTimeout(FatalError $error): bool
    {
        return fnmatch('Maximum execution time * exceeded', $error->getMessage());
    }

    protected function exitSuccessfully(): void
    {
        // After a crash PHP exits with 255, and Cloud Run then runs the job again. We need exit
        // code 0, but a direct exit() here also skips the shutdown functions of the app that
        // did not run yet. So we register ours during the shutdown, and it then runs last.
        register_shutdown_function('register_shutdown_function', fn () => exit(0));
    }

    private function onJobTimedOut(CloudTasksJob $job, WorkerOptions $options): void
    {
        try {
            // The failed() method of the job, or a listener of JobFailed, can throw. We report that
            // error and still fire JobTimedOut, because our cloud-tasks:work-job command deletes
            // the payload file after it fires, and the app can have a listener for it as well.
            rescue(fn () => $this->failTimedOutJob($job, $options));

            $this->events->dispatch(new JobTimedOut(
                $job->getConnectionName(), $job
            ));
        } finally {
            if (! $job->isDeleted() && ! $job->isReleased() && ! $job->hasFailed()) {
                $job->throwWhenReleaseFails(false);
                $job->release($this->calculateBackoff($job, $options));
            }
        }
    }

    private function failTimedOutJob(CloudTasksJob $job, WorkerOptions $options): void
    {
        $this->markJobAsFailedIfWillExceedMaxAttempts(
            $job->getConnectionName(), $job, (int) $options->maxTries, $e = $this->timeoutExceededException($job)
        );

        $this->markJobAsFailedIfWillExceedMaxExceptions(
            $job->getConnectionName(), $job, $e
        );

        $this->markJobAsFailedIfItShouldFailOnTimeout(
            $job->getConnectionName(), $job, $e
        );
    }

    private function onJobCrashed(CloudTasksJob $job, WorkerOptions $options, FatalError $error): void
    {
        // handleJobException() throws the crash as its last step. We logged
        // the crash here, so we only report errors other than the crash,
        // such as one that comes from the failed() method of that job.
        rescue(fn () => logger()->error($error->getMessage(), ['exception' => $error]), report: false);

        rescue(
            fn () => $this->handleJobException($job->getConnectionName(), $job, $options, $error),
            report: fn (Throwable $e) => $e !== $error,
        );
    }

    protected function markJobAsFailedIfWillExceedMaxExceptions($connectionName, $job, Throwable $e)
    {
        assert($job instanceof CloudTasksJob);

        if ($job->hasFailed()) {
            return;
        }

        $maxExceptions = $job->maxExceptions();

        if ($maxExceptions === null) {
            return;
        }

        $job->setExceptions($job->exceptions() + 1);

        if ($job->exceptions() < $maxExceptions) {
            return;
        }

        $this->failJob($job, $e);
    }
}
