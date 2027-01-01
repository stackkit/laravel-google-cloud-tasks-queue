<?php

declare(strict_types=1);

namespace Tests;

use Override;
use RuntimeException;
use Tests\Support\BaseJob;
use Tests\Support\JobOutput;
use Tests\Support\SimpleJob;
use Tests\Support\FailingJob;
use Tests\Support\CustomWorker;
use Tests\Support\EncryptedJob;
use Tests\Support\DispatchedJob;
use Tests\Support\JobThatCrashes;
use Illuminate\Support\Facades\DB;
use Tests\Support\JobThatTimesOut;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Testing\TestResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Queue\Events\JobFailed;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\SimpleJobWithTimeout;
use Illuminate\Queue\Events\JobTimedOut;
use Tests\Support\FailingJobWithMaxTries;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\FailingJobWithNoMaxTries;
use Tests\Support\FailingJobWithRetryUntil;
use Tests\Support\FailingJobWithMaxExceptions;
use Tests\Support\FailingJobWithUnlimitedTries;
use Tests\Support\JobThatDeletesItselfAndFails;
use Tests\Support\TimingOutJobWithMaxExceptions;
use Tests\Support\FailingListenerWithMaxExceptions;
use Tests\Support\JobThatTimesOutAndFailsOnTimeout;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Tests\Support\FailingJobWithMaxTriesAndRetryUntil;
use Tests\Support\FailingJobWithOneTryAndOneException;
use Stackkit\LaravelGoogleCloudTasksQueue\IncomingTask;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksApi;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksQueue;

class TaskHandlerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        CloudTasksApi::fake();
    }

    #[Override]
    protected function tearDown(): void
    {
        parent::tearDown();

        CloudTasksQueue::forgetWorkerOptionsCallback();
    }

    #[Test]
    public function it_can_run_a_task()
    {
        // Arrange
        Event::fake(JobOutput::class);

        // Act
        $this->dispatch(new SimpleJob)->run();

        // Assert
        Event::assertDispatched(fn (JobOutput $event) => $event->output === 'SimpleJob:success');
    }

    #[Test]
    public function it_can_run_a_task_using_the_task_connection()
    {
        // Arrange

        Event::fake(JobOutput::class);
        $this->app['config']->set('queue.default', 'non-existing-connection');

        // Act
        $job = new SimpleJob;
        $job->connection = 'my-cloudtasks-connection';
        $this->dispatch($job)->run();

        // Assert
        Event::assertDispatched(fn (JobOutput $event) => $event->output === 'SimpleJob:success');
    }

    #[Test]
    public function after_max_attempts_it_will_log_to_failed_table()
    {
        // Arrange
        $job = $this->dispatch(new FailingJobWithMaxTries);

        // Act & Assert
        $this->assertDatabaseCount('failed_jobs', 0);

        $releasedJob = $job->runAndGetReleasedJob();
        $this->assertDatabaseCount('failed_jobs', 0);

        $releasedJob = $releasedJob->runAndGetReleasedJob();
        $this->assertDatabaseCount('failed_jobs', 0);

        $releasedJob->run();
        $this->assertDatabaseCount('failed_jobs', 1);
    }

    #[Test]
    #[TestWith(['http', 'CLOUDTASKS'])]
    #[TestWith(['appengine', 'APPENGINE'])]
    public function a_job_runs_when_earlier_deliveries_did_not_reach_it(string $taskType, string $header): void
    {
        // Arrange
        Event::fake(JobOutput::class);
        $this->withTaskType($taskType);
        $dispatched = $this->dispatch(new SimpleJob);

        // Act
        $this->call(
            method: 'POST',
            uri: route('cloud-tasks.handle-task'),
            server: [
                "HTTP_X_{$header}_TASKNAME" => (string) str($dispatched->task->getName())->after('/tasks/'),
                "HTTP_X_{$header}_TASKRETRYCOUNT" => '3',
            ],
            content: $dispatched->payload,
        );

        // Assert
        Event::assertDispatched(JobOutput::class);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    #[Test]
    public function a_job_that_crashes_php_fails_after_its_tries(): void
    {
        // Arrange
        $this->workerThatStaysAlive();
        $job = $this->dispatch(new JobThatCrashes);

        // Act
        $second = $job->runAndGetReleasedJob();
        $third = $second->runAndGetReleasedJob();
        $failedBeforeLastTry = DB::table('failed_jobs')->count();
        $third->run();

        // Assert
        $this->assertSame([0, 1], [$failedBeforeLastTry, DB::table('failed_jobs')->count()]);
        $this->assertCount(3, $this->createdTasks);
    }

    #[Test]
    public function uses_worker_options_callback_and_after_max_attempts_it_will_log_to_failed_table()
    {
        // Arrange
        CloudTasksQueue::configureWorkerOptionsUsing(function (IncomingTask $task) {
            $queueTries = [
                'high' => 5,
                'low' => 1,
            ];

            return new WorkerOptions(maxTries: $queueTries[$task->queue()] ?? 1);
        });

        $job = $this->dispatch(tap(new FailingJobWithNoMaxTries, fn ($job) => $job->queue = 'high'));

        // Act & Assert
        $this->assertDatabaseCount('failed_jobs', 0);

        $releasedJob = $job->runAndGetReleasedJob();
        $this->assertDatabaseCount('failed_jobs', 0);

        $releasedJob = $releasedJob->runAndGetReleasedJob();
        $this->assertDatabaseCount('failed_jobs', 0);
        $releasedJob = $releasedJob->runAndGetReleasedJob();
        $this->assertDatabaseCount('failed_jobs', 0);
        $releasedJob = $releasedJob->runAndGetReleasedJob();
        $this->assertDatabaseCount('failed_jobs', 0);

        $releasedJob->run();
        $this->assertDatabaseCount('failed_jobs', 1);
    }

    #[Test]
    #[TestWith([new RuntimeException('no options for this queue')], 'it throws')]
    #[TestWith([null], 'it returns no options')]
    public function a_broken_worker_options_callback_does_not_lose_the_job(?RuntimeException $error): void
    {
        // Arrange
        Event::fake(JobOutput::class);
        Exceptions::fake();
        $job = $this->dispatch(new SimpleJob);
        CloudTasksQueue::configureWorkerOptionsUsing(fn () => $error ? throw $error : null);

        // Act
        $broken = $this->handle($job);
        CloudTasksQueue::forgetWorkerOptionsCallback();
        $repaired = $this->handle($job);

        // Assert
        $broken->assertServerError();
        $repaired->assertOk();
        Exceptions::assertReportedCount(1);
        Event::assertDispatchedTimes(JobOutput::class, 1);
    }

    #[Test]
    public function after_max_attempts_it_will_no_longer_execute_the_task()
    {
        // Arrange
        Event::fake([JobOutput::class]);
        $job = $this->dispatch(new FailingJob);

        // Act & Assert
        $releasedJob = $job->runAndGetReleasedJob();
        Event::assertDispatched(JobOutput::class, 1);
        $this->assertDatabaseCount('failed_jobs', 0);

        $releasedJob = $releasedJob->runAndGetReleasedJob();
        Event::assertDispatched(JobOutput::class, 2);
        $this->assertDatabaseCount('failed_jobs', 0);

        $releasedJob->run();
        Event::assertDispatched(JobOutput::class, 4);
        $this->assertDatabaseCount('failed_jobs', 1);
    }

    #[Test]
    #[TestWith([['now' => '2020-01-01 00:00:00', 'try_at' => '2020-01-01 00:00:00', 'should_fail' => false]])]
    #[TestWith([['now' => '2020-01-01 00:00:00', 'try_at' => '2020-01-01 00:04:59', 'should_fail' => false]])]
    #[TestWith([['now' => '2020-01-01 00:00:00', 'try_at' => '2020-01-01 00:05:00', 'should_fail' => true]])]
    public function after_max_retry_until_it_will_log_to_failed_table(array $args)
    {
        // Arrange
        $this->travelTo($args['now']);

        $job = $this->dispatch(new FailingJobWithRetryUntil);

        // Act
        $releasedJob = $job->runAndGetReleasedJob();

        // Assert
        $this->assertDatabaseCount('failed_jobs', 0);

        // Act
        $this->travelTo($args['try_at']);
        $releasedJob->run();

        // Assert
        $this->assertDatabaseCount('failed_jobs', $args['should_fail'] ? 1 : 0);
    }

    #[Test]
    public function test_unlimited_max_attempts()
    {
        // Assert
        Event::fake(JobOutput::class);

        // Act
        $job = $this->dispatch(new FailingJobWithUnlimitedTries);

        foreach (range(0, 50) as $attempt) {
            usleep(1000);
            $job = $job->runAndGetReleasedJob();
        }

        Event::assertDispatched(JobOutput::class, 51);
    }

    #[Test]
    public function test_max_attempts_in_combination_with_retry_until()
    {
        // Arrange
        $this->travelTo('2020-01-01 00:00:00');

        $job = $this->dispatch(new FailingJobWithMaxTriesAndRetryUntil);

        // When retryUntil is specified, the maxAttempts is ignored.

        // Act & Assert

        // The max attempts is 3, but the retryUntil is set to 5 minutes from now.
        // So when we attempt the job 4 times, it should still not fail.
        $job = $job
            ->runAndGetReleasedJob()
            ->runAndGetReleasedJob()
            ->runAndGetReleasedJob()
            ->runAndGetReleasedJob();

        $this->assertDatabaseCount('failed_jobs', 0);

        // Now we travel to 5 minutes from now, and the job should fail.
        $this->travelTo('2020-01-01 00:05:00');
        $job->run();
        $this->assertDatabaseCount('failed_jobs', 1);
    }

    #[Test]
    public function after_max_exceptions_it_will_log_to_failed_table()
    {
        // Arrange
        Event::fake([JobOutput::class]);
        $job = $this->dispatch(new FailingJobWithMaxExceptions);

        // Act
        $job->runAndGetReleasedJob()->runAndGetReleasedJob()->run();

        // Assert
        Event::assertDispatched(JobOutput::class, 4);
        $this->assertDatabaseCount('failed_jobs', 1);
    }

    #[Test]
    public function max_exceptions_count_without_a_shared_cache()
    {
        // Arrange
        config()->set('cache.default', 'array');
        $job = $this->dispatch(new FailingJobWithMaxExceptions);

        // Act
        $job = $job->runAndGetReleasedJob();
        Cache::flush();
        $job = $job->runAndGetReleasedJob();
        Cache::flush();
        $job->run();

        // Assert
        $this->assertDatabaseCount('failed_jobs', 1);
    }

    #[Test]
    public function queued_listener_after_max_exceptions_it_will_log_to_failed_table()
    {
        // Arrange
        Event::fake([JobOutput::class]);
        Event::listen('max-exceptions', FailingListenerWithMaxExceptions::class);
        event('max-exceptions');
        $task = end($this->createdTasks);
        $listener = new DispatchedJob($task->getHttpRequest()->getBody(), $task, $this);

        // Act
        $listener->runAndGetReleasedJob()->runAndGetReleasedJob()->run();

        // Assert
        Event::assertDispatched(JobOutput::class, 4);
        $this->assertDatabaseCount('failed_jobs', 1);
    }

    #[Test]
    public function timeouts_count_as_exceptions()
    {
        // Arrange
        $this->workerThatStaysAlive();
        $job = $this->dispatch(new TimingOutJobWithMaxExceptions);

        // Act
        $job = $job->runAndGetReleasedJob();
        $this->assertDatabaseCount('failed_jobs', 0);
        $job->run();

        // Assert
        $this->assertDatabaseCount('failed_jobs', 1);
    }

    #[Test]
    public function old_payloads_without_an_exception_count_start_at_zero()
    {
        // Arrange
        $job = $this->dispatch(new FailingJobWithMaxExceptions);
        $payload = json_decode($job->payload, true);
        unset($payload['internal']['exceptions']);
        $job = new DispatchedJob(json_encode($payload), $job->task, $this);

        // Act
        $job = $job->runAndGetReleasedJob()->runAndGetReleasedJob();
        $this->assertDatabaseCount('failed_jobs', 0);
        $job->run();

        // Assert
        $this->assertDatabaseCount('failed_jobs', 1);
    }

    #[Test]
    #[TestWith([new FailingJobWithMaxTries, 3, 0], 'max tries')]
    #[TestWith([new FailingJobWithMaxExceptions, 3, 3], 'max exceptions')]
    #[TestWith([new TimingOutJobWithMaxExceptions, 2, 2], 'timeout')]
    public function a_listener_sees_the_counts_of_a_failed_job_and_a_retry_starts_at_zero(
        BaseJob $job,
        int $attempts,
        int $exceptions,
    ): void {
        // Arrange
        $this->workerThatStaysAlive();
        $seen = [];
        Event::listen(JobFailed::class, function (JobFailed $event) use (&$seen) {
            $seen[] = [$event->job->attempts(), $event->job->exceptions()];
        });
        $dispatched = $this->dispatch($job);

        // Act
        foreach (range(1, $attempts) as $attempt) {
            $dispatched = $dispatched->runAndGetReleasedJob();
        }

        // Assert
        $failed = json_decode(DB::table('failed_jobs')->sole()->payload, true);
        $this->assertSame([[$attempts, $exceptions]], $seen);
        $this->assertSame([0, 0], [$failed['internal']['attempts'], $failed['internal']['exceptions']]);
    }

    #[Test]
    public function a_job_at_both_limits_fails_once()
    {
        // Arrange
        Event::fake([JobOutput::class]);
        $job = $this->dispatch(new FailingJobWithOneTryAndOneException);

        // Act
        $job->run();

        // Assert
        $failed = fn (JobOutput $event) => $event->output === 'FailingJob:failed';
        $this->assertCount(1, Event::dispatched(JobOutput::class, $failed));
    }

    #[Test]
    public function it_can_handle_encrypted_jobs()
    {
        // Arrange
        Event::fake(JobOutput::class);

        // Act
        $job = $this->dispatch(new EncryptedJob);
        $job->run();

        // Assert
        Event::assertDispatched(fn (JobOutput $event) => $event->output === 'EncryptedJob:success');
    }

    #[Test]
    public function failing_jobs_are_released()
    {
        // Arrange
        Event::fake(JobReleasedAfterException::class);

        // Act
        $job = $this->dispatch(new FailingJob);

        CloudTasksApi::assertDeletedTaskCount(0);
        CloudTasksApi::assertCreatedTaskCount(1);
        CloudTasksApi::assertTaskNotDeleted($job->task->getName());

        $job->run();

        CloudTasksApi::assertCreatedTaskCount(2);
        Event::assertDispatched(JobReleasedAfterException::class, function ($event) {
            return $event->job->attempts() === 1;
        });
    }

    #[Test]
    public function attempts_are_tracked_internally()
    {
        // Arrange
        Event::fake(JobReleasedAfterException::class);

        // Act & Assert
        $job = $this->dispatch(new FailingJob);

        $released = $job->runAndGetReleasedJob();

        Event::assertDispatched(JobReleasedAfterException::class, function ($event) use (&$releasedJob) {
            $releasedJob = $event->job->getRawBody();

            return $event->job->attempts() === 1;
        });

        $released->run();

        Event::assertDispatched(JobReleasedAfterException::class, function ($event) {
            return $event->job->attempts() === 2;
        });
    }

    #[Test]
    public function retried_jobs_get_a_new_name()
    {
        // Arrange
        Event::fake(JobReleasedAfterException::class);
        CloudTasksApi::fake();

        // Act & Assert
        $this->assertCount(0, $this->createdTasks);
        $this->dispatch(new FailingJob)->runAndGetReleasedJob();
        $this->assertCount(2, $this->createdTasks);
        $this->assertNotEquals($this->createdTasks[0]->getName(), $this->createdTasks[1]->getName());
    }

    #[Test]
    public function test_job_timeout()
    {
        // Arrange
        Event::fake(JobReleasedAfterException::class);

        // Act
        $this->dispatch(new SimpleJobWithTimeout)->run();

        // Assert
        Event::assertDispatched(JobReleasedAfterException::class);
    }

    #[Test]
    public function a_job_that_deletes_itself_and_then_fails_is_not_released()
    {
        // Arrange
        Event::fake(JobReleasedAfterException::class);

        // Act
        $this->dispatch(new JobThatDeletesItselfAndFails)->run();

        // Assert
        Event::assertNotDispatched(JobReleasedAfterException::class);
        CloudTasksApi::assertCreatedTaskCount(1);
    }

    #[Test]
    public function a_timeout_releases_the_job_and_ends_the_request_successfully()
    {
        // Arrange
        $worker = $this->workerThatStaysAlive();

        // Act
        $this->dispatch(new JobThatTimesOut)->run();

        // Assert
        $this->assertTrue($worker->exitedSuccessfully);
        CloudTasksApi::assertCreatedTaskCount(2);
    }

    #[Test]
    public function a_timed_out_job_that_fails_on_timeout_fails_once()
    {
        // Arrange
        Event::fake([JobOutput::class, JobFailed::class]);
        $this->workerThatStaysAlive();

        // Act
        $this->dispatch(new JobThatTimesOutAndFailsOnTimeout)->run();

        // Assert
        Event::assertDispatchedTimes(JobOutput::class, 1);
        Event::assertDispatchedTimes(JobFailed::class, 1);
    }

    #[Test]
    public function a_timeout_is_handled_for_the_job_that_timed_out()
    {
        // Arrange
        Event::fake(JobTimedOut::class);
        $this->workerThatStaysAlive();
        $this->dispatch(new SimpleJob)->run();
        $this->dispatch(new SimpleJob)->run();

        // Act
        $this->dispatch(new JobThatTimesOut)->run();

        // Assert
        Event::assertDispatchedTimes(JobTimedOut::class, 1);
        Event::assertDispatched(
            JobTimedOut::class,
            fn (JobTimedOut $event) => $event->job->resolveName() === JobThatTimesOut::class
        );
    }

    #[Test]
    public function a_timeout_with_a_broken_listener_still_releases_the_job()
    {
        // Arrange
        $worker = $this->workerThatStaysAlive();
        Event::listen(JobTimedOut::class, fn () => throw new RuntimeException('The listener is broken'));

        // Act
        $this->dispatch(new JobThatTimesOut)->run();

        // Assert
        $this->assertTrue($worker->exitedSuccessfully);
        CloudTasksApi::assertCreatedTaskCount(2);
    }

    #[Test]
    public function a_custom_worker_can_override_the_exception_handling_of_laravel()
    {
        // Arrange
        Event::fake(JobOutput::class);
        $this->useWorker(CustomWorker::class);

        // Act
        $this->dispatch(new FailingJob)->run();

        // Assert
        $this->assertSame(
            ['FailingJob:running', 'CustomWorker:exception', 'CustomWorker:max-exceptions'],
            Event::dispatched(JobOutput::class)->flatten()->pluck('output')->all(),
        );
        CloudTasksApi::assertCreatedTaskCount(2);
    }

    private function handle(DispatchedJob $job): TestResponse
    {
        return $this->call(
            method: 'POST',
            uri: route('cloud-tasks.handle-task'),
            server: ['HTTP_X_CLOUDTASKS_TASKNAME' => (string) str($job->task->getName())->after('/tasks/')],
            content: $job->payload,
        );
    }
}
