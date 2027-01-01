<?php

declare(strict_types=1);

namespace Stackkit\LaravelGoogleCloudTasksQueue;

use Throwable;

use function Safe\set_time_limit;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Worker as LaravelWorker;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Illuminate\Queue\Events\JobReleasedAfterException;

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
    private ?CloudTasksJob $job = null;

    private WorkerOptions $options;

    private bool $listensForTimeouts = false;

    public function process($connectionName, $job, WorkerOptions $options): void
    {
        assert($job instanceof CloudTasksJob);

        set_time_limit(max($this->timeoutForJob($job, $options), 0));

        $this->listenForTimeouts();

        [$this->job, $this->options] = [$job, $options];

        try {
            parent::process($connectionName, $job, $options);
        } finally {
            $this->job = null;
        }
    }

    // Laravel announces the release in the same finally block that releases the job.
    // Our release fails the job instead of throwing when Cloud Tasks refuses it,
    // so we copy this method to announce only a release that really happened.
    protected function handleJobException($connectionName, $job, WorkerOptions $options, Throwable $e)
    {
        try {
            if (! $job->hasFailed()) {
                $this->markJobAsFailedIfWillExceedMaxAttempts($connectionName, $job, (int) $options->maxTries, $e);
                $this->markJobAsFailedIfWillExceedMaxExceptions($connectionName, $job, $e);
            }

            $this->raiseExceptionOccurredJobEvent($connectionName, $job, $e);
        } finally {
            $this->releaseAfterException($connectionName, $job, $options);
        }

        throw $e;
    }

    private function releaseAfterException(string $connectionName, Job $job, WorkerOptions $options): void
    {
        if ($job->isDeleted() || $job->isReleased() || $job->hasFailed()) {
            return;
        }

        $job->release($backoff = $this->calculateBackoff($job, $options));

        // A failed release has failed the job, and Laravel's own drivers would have
        // thrown before this event. We return early, so listeners only hear that
        // the job failed and never about a release that did not happen.
        if ($job->hasFailed()) {
            return;
        }

        $this->events->dispatch(new JobReleasedAfterException($connectionName, $job, $backoff));
    }

    private function listenForTimeouts(): void
    {
        if ($this->listensForTimeouts) {
            return;
        }

        $this->exceptions->reportable(fn (FatalError $error) => $this->onFatalError($error));

        $this->listensForTimeouts = true;
    }

    private function onFatalError(FatalError $error): ?bool
    {
        // A timeout still leaves us enough memory to fail or release the job here.
        // Any other fatal error, like running out of memory, leaves too little,
        // so it ends in a 500 and the task handler counts the retry instead.
        if (! $this->job || ! $this->isTimeout($error)) {
            return null;
        }

        $this->onJobTimedOut($this->job, $this->options);

        $this->exitSuccessfully();

        return false;
    }

    private function isTimeout(FatalError $error): bool
    {
        return fnmatch('Maximum execution time * exceeded', $error->getMessage());
    }

    protected function exitSuccessfully(): void
    {
        response()->noContent()->send();

        exit(0);
    }

    private function onJobTimedOut(CloudTasksJob $job, WorkerOptions $options): void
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

        $this->events->dispatch(new JobTimedOut(
            $job->getConnectionName(), $job
        ));

        if (! $job->isDeleted() && ! $job->isReleased() && ! $job->hasFailed()) {
            $job->release($this->calculateBackoff($job, $options));
        }
    }

    protected function markJobAsFailedIfWillExceedMaxExceptions($connectionName, $job, Throwable $e): void
    {
        assert($job instanceof CloudTasksJob);

        // When the max attempts check has already failed this job, the listener
        // set the exception count back to 0. If we counted it again, we would
        // fail the job a second time, so we leave a failed job alone here.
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
