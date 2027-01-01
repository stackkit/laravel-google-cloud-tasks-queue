<?php

declare(strict_types=1);

namespace Tests;

use Error;
use Override;
use ArrayObject;
use Tests\Support\JobOutput;
use Tests\Support\FailingJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\FlakyCloudTasksApi;
use Illuminate\Queue\Events\JobFailed;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\JobThatWillBeReleased;
use Tests\Support\JobThatHitsTheTimeLimit;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksApi;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksQueue;
use Stackkit\LaravelGoogleCloudTasksQueue\CouldNotReleaseJob;
use Stackkit\LaravelGoogleCloudTasksQueue\Events\JobReleased;

class ReleaseTest extends TestCase
{
    private FlakyCloudTasksApi $api;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        CloudTasksApi::swap($this->api = new FlakyCloudTasksApi);
    }

    #[Override]
    protected function tearDown(): void
    {
        CloudTasksQueue::forgetHandlerUrlCallback();
        putenv('CLOUD_TASKS_PAYLOAD');
        putenv('CLOUD_TASKS_TASK_NAME');

        parent::tearDown();
    }

    #[Test]
    public function a_failed_create_task_during_release_fails_the_job()
    {
        // Arrange
        Event::fake([JobReleased::class, JobOutput::class]);
        $failed = $this->listenForFailedJobs();
        $dispatched = $this->dispatch(new FailingJob);
        $this->api->failing = true;

        // Act
        $response = $this->handle($dispatched);

        // Assert
        $response->assertOk();
        $this->assertJobFailedOnce($failed);
        Event::assertNotDispatched(JobReleased::class);
        Event::assertDispatched(fn (JobOutput $event) => $event->output === 'FailingJob:failed');
    }

    #[Test]
    public function a_failed_create_task_during_a_release_by_the_job_fails_the_job()
    {
        // Arrange
        Event::fake(JobReleased::class);
        $failed = $this->listenForFailedJobs();
        $dispatched = $this->dispatch(new JobThatWillBeReleased(10));
        $this->api->failing = true;

        // Act
        $response = $this->handle($dispatched);

        // Assert
        $response->assertOk();
        $this->assertJobFailedOnce($failed);
        Event::assertNotDispatched(JobReleased::class);
    }

    #[Test]
    public function a_failed_release_after_a_timeout_fails_the_job()
    {
        // Arrange
        Event::fake(JobReleased::class);
        $failed = $this->listenForFailedJobs();
        $this->workerThatStaysAlive();
        $dispatched = $this->dispatch(new JobThatHitsTheTimeLimit);
        $this->api->failing = true;

        // Act
        $response = $this->handle($dispatched);

        // Assert
        $response->assertOk();
        $this->assertJobFailedOnce($failed);
        Event::assertNotDispatched(JobReleased::class);
    }

    #[Test]
    public function a_working_release_after_a_timeout_retries_the_job()
    {
        // Arrange
        $this->workerThatStaysAlive();
        $dispatched = $this->dispatch(new JobThatHitsTheTimeLimit);

        // Act
        $this->handle($dispatched);

        // Assert
        $this->assertCount(2, $this->createdTasks);
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    #[Test]
    public function a_job_that_fails_without_a_release_problem_still_returns_ok()
    {
        // Arrange
        $dispatched = $this->dispatch(new FailingJob);

        // Act
        $response = $this->handle($dispatched);

        // Assert
        $response->assertOk();
        $this->assertCount(2, $this->createdTasks);
    }

    #[Test]
    public function a_failed_create_task_during_release_fails_the_job_in_the_cloud_run_job_command()
    {
        // Arrange
        Event::fake(JobReleased::class);
        $failed = $this->listenForFailedJobs();
        $dispatched = $this->dispatch(new FailingJob);
        putenv('CLOUD_TASKS_PAYLOAD='.base64_encode($dispatched->payload));
        putenv('CLOUD_TASKS_TASK_NAME=test-task-name');
        $this->api->failing = true;

        // Act
        $exitCode = Artisan::call('cloud-tasks:work-job');

        // Assert
        $this->assertSame(0, $exitCode);
        $this->assertJobFailedOnce($failed);
        Event::assertNotDispatched(JobReleased::class);
    }

    #[Test]
    public function the_cloud_run_job_command_still_succeeds_when_the_release_works()
    {
        // Arrange
        $dispatched = $this->dispatch(new FailingJob);
        putenv('CLOUD_TASKS_PAYLOAD='.base64_encode($dispatched->payload));
        putenv('CLOUD_TASKS_TASK_NAME=test-task-name');

        // Act & Assert
        $this->artisan('cloud-tasks:work-job')->assertSuccessful();
        $this->assertCount(2, $this->createdTasks);
    }

    #[Test]
    public function a_failed_release_after_an_exception_is_not_announced_as_a_release()
    {
        // Arrange
        Event::fake(JobReleasedAfterException::class);
        $dispatched = $this->dispatch(new FailingJob);
        $this->api->failing = true;

        // Act
        $this->handle($dispatched);

        // Assert
        $this->assertSame(1, DB::table('failed_jobs')->count());
        Event::assertNotDispatched(JobReleasedAfterException::class);
    }

    #[Test]
    public function a_failed_release_after_an_exception_is_not_announced_in_the_cloud_run_job_command()
    {
        // Arrange
        Event::fake(JobReleasedAfterException::class);
        $this->runInCloudRun($this->dispatch(new FailingJob));
        $this->api->failing = true;

        // Act
        Artisan::call('cloud-tasks:work-job');

        // Assert
        $this->assertSame(1, DB::table('failed_jobs')->count());
        Event::assertNotDispatched(JobReleasedAfterException::class);
    }

    #[Test]
    public function a_failed_release_after_a_timeout_in_an_exception_listener_fails_the_job()
    {
        // Arrange
        $worker = $this->workerThatStaysAlive();
        $failed = $this->listenForFailedJobs();
        Event::listen(JobExceptionOccurred::class, fn () => report(
            new FatalError('Maximum execution time of 30 seconds exceeded', 500, [
                'file' => __FILE__,
                'line' => __LINE__,
            ])
        ));
        $dispatched = $this->dispatch(new FailingJob);
        $this->api->failing = true;

        // Act
        $this->handle($dispatched);

        // Assert
        $this->assertTrue($worker->exitedSuccessfully);
        $this->assertJobFailedOnce($failed);
    }

    #[Test]
    public function a_working_release_after_an_exception_is_announced()
    {
        // Arrange
        Event::fake(JobReleasedAfterException::class);
        $dispatched = $this->dispatch(new FailingJob);

        // Act
        $this->handle($dispatched);

        // Assert
        Event::assertDispatched(JobReleasedAfterException::class);
    }

    #[Test]
    public function listeners_of_a_release_after_an_exception_get_that_exception()
    {
        $this->skipBeforeLaravel('13.22.0');

        // Arrange
        Event::fake(JobReleasedAfterException::class);
        $dispatched = $this->dispatch(new FailingJob);

        // Act
        $this->handle($dispatched);

        // Assert
        Event::assertDispatched(
            fn (JobReleasedAfterException $event) => $event->exception?->getMessage() === 'simulating a failing job'
        );
    }

    #[Test]
    public function a_job_with_an_exception_that_must_not_be_retried_fails_at_once()
    {
        $this->skipBeforeLaravel('13.17.0');

        // Arrange
        Event::fake(JobOutput::class);
        $this->app[ExceptionHandler::class]->dontRetry(Error::class);
        $dispatched = $this->dispatch(new FailingJob);

        // Act
        $this->handle($dispatched);

        // Assert
        $this->assertSame(
            ['FailingJob:running', 'FailingJob:failed'],
            Event::dispatched(JobOutput::class)->flatten()->pluck('output')->all(),
        );
        $this->assertDatabaseCount('failed_jobs', 1);
        $this->assertCount(1, $this->createdTasks);
    }

    #[Test]
    public function a_working_release_after_an_exception_is_announced_in_the_cloud_run_job_command()
    {
        // Arrange
        Event::fake(JobReleasedAfterException::class);
        $this->runInCloudRun($this->dispatch(new FailingJob));

        // Act
        Artisan::call('cloud-tasks:work-job');

        // Assert
        Event::assertDispatched(JobReleasedAfterException::class);
    }

    #[Test]
    public function a_failing_handler_url_callback_during_release_fails_the_job()
    {
        // Arrange
        $failed = $this->listenForFailedJobs();
        $dispatched = $this->dispatch(new FailingJob);
        CloudTasksQueue::configureHandlerUrlUsing(static fn () => throw new \RuntimeException('no url'));

        // Act
        $response = $this->handle($dispatched);

        // Assert
        $response->assertOk();
        $this->assertJobFailedOnce($failed);
    }

    private function handle(Support\DispatchedJob $dispatched)
    {
        return $this->call(
            method: 'POST',
            uri: route('cloud-tasks.handle-task'),
            server: ['HTTP_X_CLOUDTASKS_TASKNAME' => (string) str($dispatched->task->getName())->after('/tasks/')],
            content: $dispatched->payload,
        );
    }

    private function skipBeforeLaravel(string $version): void
    {
        if (version_compare($this->app->version(), $version, '<')) {
            $this->markTestSkipped("Needs Laravel {$version}.");
        }
    }

    private function runInCloudRun(Support\DispatchedJob $dispatched): void
    {
        putenv('CLOUD_TASKS_PAYLOAD='.base64_encode($dispatched->payload));
        putenv('CLOUD_TASKS_TASK_NAME=test-task-name');
    }

    private function listenForFailedJobs(): ArrayObject
    {
        $failed = new ArrayObject;

        Event::listen(JobFailed::class, fn (JobFailed $event) => $failed->append($event));

        return $failed;
    }

    private function assertJobFailedOnce(ArrayObject $failed): void
    {
        $this->assertCount(1, $this->createdTasks);
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertCount(1, $failed);
        $this->assertInstanceOf(CouldNotReleaseJob::class, $failed[0]->exception);
        $this->assertNotNull($failed[0]->exception->getPrevious());
        $this->assertSame(1, $failed[0]->job->attempts());
    }
}
