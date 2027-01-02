<?php

declare(strict_types=1);

namespace Tests;

use Error;
use Override;
use Tests\Support\JobOutput;
use Tests\Support\SimpleJob;
use Tests\Support\FailingJob;
use Tests\Support\UserCreated;
use Google\Cloud\Tasks\V2\Task;
use Illuminate\Support\Facades\DB;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Testing\TestResponse;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\ListenerOnOtherConnection;
use Tests\Support\DelayedListenerOnHighQueue;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksApi;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksQueue;
use Stackkit\LaravelGoogleCloudTasksQueue\ConnectionNotConfigured;

class QueueAndConnectionInPayloadTest extends TestCase
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        CloudTasksApi::fake();
        Event::fake(JobOutput::class);

        $this->app['config']->set('queue.connections.crj', [
            ...config('queue.connections.my-cloudtasks-connection'),
            'queue' => 'crj-default',
            'project' => 'crj-project',
            'cloud_run_job' => true,
            'cloud_run_job_name' => 'worker',
        ]);
    }

    #[Override]
    protected function tearDown(): void
    {
        parent::tearDown();

        CloudTasksQueue::forgetWorkerOptionsCallback();
        putenv('CLOUD_TASKS_PAYLOAD');
        putenv('CLOUD_TASKS_TASK_NAME');
    }

    #[Test]
    public function a_job_pushed_to_another_connection_runs_on_that_connection(): void
    {
        // Act
        Queue::connection('my-other-cloudtasks-connection')->push(new SimpleJob);

        // Assert
        $this->handle($this->lastTask())->assertOk();
        $this->assertRan('SimpleJob:success');
    }

    #[Test]
    public function a_job_pushed_later_to_another_connection_runs_on_that_connection(): void
    {
        // Act
        Queue::connection('my-other-cloudtasks-connection')->later(10, new SimpleJob);

        // Assert
        $this->handle($this->lastTask())->assertOk();
        $this->assertRan('SimpleJob:success');
    }

    #[Test]
    public function a_job_pushed_later_on_a_queue_runs_from_that_queue(): void
    {
        // Act
        Queue::laterOn('high', 10, new SimpleJob);

        // Assert
        $this->assertStringContainsString('/queues/high/', $this->lastTask()->getName());
        $this->handle($this->lastTask())->assertOk();
        $this->assertRan('SimpleJob:success');
    }

    #[Test]
    public function a_delayed_listener_on_a_queue_runs_from_that_queue(): void
    {
        // Arrange
        Event::listen(UserCreated::class, DelayedListenerOnHighQueue::class);

        // Act
        event(new UserCreated);

        // Assert
        $this->assertStringContainsString('/queues/high/', $this->lastTask()->getName());
        $this->handle($this->lastTask())->assertOk();
        $this->assertRan('DelayedListenerOnHighQueue:success');
    }

    #[Test]
    public function a_listener_on_another_connection_runs_on_that_connection(): void
    {
        // Arrange
        Event::listen(UserCreated::class, ListenerOnOtherConnection::class);

        // Act
        event(new UserCreated);

        // Assert
        $this->handle($this->lastTask())->assertOk();
        $this->assertRan('ListenerOnOtherConnection:success');
    }

    #[Test]
    public function a_closure_pushed_on_a_queue_runs_from_that_queue(): void
    {
        // Act
        Queue::pushOn('high', static fn () => event(new JobOutput('closure:success')));

        // Assert
        $this->assertStringContainsString('/queues/high/', $this->lastTask()->getName());
        $this->handle($this->lastTask())->assertOk();
        $this->assertRan('closure:success');
    }

    #[Test]
    public function a_closure_pushed_later_on_a_queue_runs_from_that_queue(): void
    {
        // Act
        Queue::laterOn('high', 10, static fn () => event(new JobOutput('closure:success')));

        // Assert
        $this->handle($this->lastTask())->assertOk();
        $this->assertRan('closure:success');
    }

    #[Test]
    public function bulk_jobs_on_another_connection_run_on_that_connection(): void
    {
        // Act
        Queue::connection('my-other-cloudtasks-connection')->bulk([new SimpleJob, new SimpleJob], queue: 'high');

        // Assert
        $this->assertCount(2, $this->createdTasks);
        $this->handle($this->createdTasks[0])->assertOk();
        $this->handle($this->createdTasks[1])->assertOk();
        Event::assertDispatchedTimes(JobOutput::class, 2);
    }

    #[Test]
    public function a_batch_on_another_connection_runs_on_that_connection(): void
    {
        // Arrange
        $batch = Bus::batch([new SimpleJob, new SimpleJob])
            ->onConnection('my-other-cloudtasks-connection')
            ->onQueue('high')
            ->dispatch();

        // Act
        $this->handle($this->createdTasks[0])->assertOk();
        $this->handle($this->createdTasks[1])->assertOk();

        // Assert
        $this->assertTrue(Bus::findBatch($batch->id)->finished());
    }

    #[Test]
    public function a_job_runs_when_the_default_connection_is_not_cloud_tasks(): void
    {
        // Arrange
        $this->app['config']->set('queue.default', 'sync');

        // Act
        Queue::connection('my-cloudtasks-connection')->push(new SimpleJob);

        // Assert
        $this->handle($this->lastTask())->assertOk();
        $this->assertRan('SimpleJob:success');
    }

    #[Test]
    public function a_released_job_keeps_its_queue_and_connection(): void
    {
        // Arrange
        Queue::connection('my-other-cloudtasks-connection')->pushOn('high', new FailingJob);

        // Act
        $this->handle($this->lastTask())->assertOk();

        // Assert
        $this->assertStringStartsWith(
            'projects/other-my-test-project/locations/europe-west6/queues/high/',
            $this->lastTask()->getName(),
        );
        $this->handle($this->lastTask())->assertOk();
        Event::assertDispatchedTimes(JobOutput::class, 2);
    }

    #[Test]
    public function a_retried_failed_job_goes_back_to_its_queue_and_connection(): void
    {
        // Arrange
        CloudTasksQueue::configureWorkerOptionsUsing(fn () => new WorkerOptions(maxTries: 1));
        Queue::connection('my-other-cloudtasks-connection')
            ->pushOn('high', static fn () => throw new Error('closure failed'));
        $this->handle($this->lastTask())->assertOk();

        // Act
        $this->artisan('queue:retry', ['id' => ['all']])->assertSuccessful();

        // Assert
        $this->assertStringStartsWith(
            'projects/other-my-test-project/locations/europe-west6/queues/high/',
            $this->lastTask()->getName(),
        );
        $this->handle($this->lastTask())->assertOk();
        $this->assertDatabaseCount('failed_jobs', 1);
    }

    #[Test]
    public function a_payload_from_before_the_fix_still_runs_on_the_command_connection_and_queue(): void
    {
        // Arrange
        dispatch((new SimpleJob)->onConnection('my-other-cloudtasks-connection')->onQueue('high'));
        $task = $this->lastTask();

        // Act
        $response = $this->handle($task, $this->withoutDestination($this->bodyOf($task)));

        // Assert
        $response->assertOk();
        $this->assertRan('SimpleJob:success');
    }

    #[Test]
    public function a_payload_from_before_the_fix_without_queue_or_connection_uses_the_defaults(): void
    {
        // Arrange
        Queue::push(new SimpleJob);
        $task = $this->lastTask();

        // Act
        $response = $this->handle($task, $this->withoutDestination($this->bodyOf($task)));

        // Assert
        $response->assertOk();
        $this->assertRan('SimpleJob:success');
    }

    #[Test]
    #[TestWith(['HTTP_X_CLOUDTASKS_QUEUENAME'])]
    #[TestWith(['HTTP_X_APPENGINE_QUEUENAME'])]
    public function a_payload_from_before_the_fix_without_queue_stays_on_the_queue_it_came_from(string $header): void
    {
        // Arrange
        Queue::laterOn('high', 10, (new FailingJob)->onQueue('low'));
        $task = $this->lastTask();

        // Act
        $response = $this->handle($task, $this->withoutDestination($this->bodyOf($task)), [$header => 'high']);

        // Assert
        $response->assertOk();
        $this->assertRan('FailingJob:running');
        $this->assertCount(2, $this->createdTasks);
        $this->assertStringContainsString('/queues/high/', $this->lastTask()->getName());
    }

    #[Test]
    public function a_handler_without_the_dispatching_connection_runs_on_its_default(): void
    {
        // Arrange
        Queue::push(new SimpleJob);
        $this->renameConnection('my-cloudtasks-connection', to: 'handler');

        // Act
        $response = $this->handle($this->lastTask());

        // Assert
        $response->assertOk();
        $this->assertRan('SimpleJob:success');
    }

    #[Test]
    public function an_unknown_payload_connection_is_reported_once_and_falls_back(): void
    {
        // Arrange
        Exceptions::fake();
        Queue::push(new SimpleJob);
        $this->renameConnection('my-cloudtasks-connection', to: 'handler');

        // Act
        $response = $this->handle($this->lastTask());

        // Assert
        $response->assertOk();
        $this->assertRan('SimpleJob:success');
        $this->assertReportedOnce('my-cloudtasks-connection');
    }

    #[Test]
    public function an_unknown_command_connection_is_reported_once_and_falls_back(): void
    {
        // Arrange
        Exceptions::fake();
        dispatch((new SimpleJob)->onConnection('my-other-cloudtasks-connection'));
        $task = $this->lastTask();
        $this->renameConnection('my-other-cloudtasks-connection', to: 'handler');

        // Act
        $response = $this->handle($task, $this->withoutDestination($this->bodyOf($task)));

        // Assert
        $response->assertOk();
        $this->assertRan('SimpleJob:success');
        $this->assertReportedOnce('my-other-cloudtasks-connection');
    }

    #[Test]
    public function the_same_unknown_connection_in_payload_and_command_is_reported_once(): void
    {
        // Arrange
        Exceptions::fake();
        dispatch((new SimpleJob)->onConnection('my-other-cloudtasks-connection'));
        $this->renameConnection('my-other-cloudtasks-connection', to: 'handler');

        // Act
        $response = $this->handle($this->lastTask());

        // Assert
        $response->assertOk();
        $this->assertReportedOnce('my-other-cloudtasks-connection');
    }

    #[Test]
    public function a_cloud_run_job_pushed_to_its_connection_is_released_to_cloud_run(): void
    {
        // Arrange
        Queue::connection('crj')->push(new FailingJob);

        // Act
        $this->workJob($this->lastTask());

        // Assert
        $released = $this->lastTask();
        $this->assertStringStartsWith('projects/crj-project/', $released->getName());
        $this->assertStringContainsString('run.googleapis.com', $released->getHttpRequest()->getUrl());
    }

    #[Test]
    public function a_cloud_run_job_closure_on_a_queue_fails_into_that_queue_and_connection(): void
    {
        // Arrange
        CloudTasksQueue::configureWorkerOptionsUsing(fn () => new WorkerOptions(maxTries: 1));
        Queue::connection('crj')->pushOn('high', static fn () => throw new Error('closure failed'));

        // Act
        $this->workJob($this->lastTask());

        // Assert
        $row = DB::table('failed_jobs')->sole();
        $this->assertSame('crj', $row->connection);
        $this->assertSame('high', $row->queue);
    }

    #[Test]
    public function a_cloud_run_job_pushed_later_on_a_queue_is_released_to_that_queue(): void
    {
        // Arrange
        Queue::connection('crj')->laterOn('high', 10, new FailingJob);

        // Act
        $this->workJob($this->lastTask());

        // Assert
        $this->assertStringStartsWith(
            'projects/crj-project/locations/europe-west6/queues/high/',
            $this->lastTask()->getName(),
        );
    }

    private function assertRan(string $output): void
    {
        Event::assertDispatched(fn (JobOutput $event) => $event->output === $output);
    }

    private function assertReportedOnce(string $connection): void
    {
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(
            fn (ConnectionNotConfigured $e) => str_contains($e->getMessage(), "[$connection]")
        );
    }

    private function renameConnection(string $from, string $to): void
    {
        config([
            "queue.connections.$to" => config("queue.connections.$from"),
            "queue.connections.$from" => null,
            'queue.default' => $to,
        ]);
    }

    private function lastTask(): Task
    {
        return end($this->createdTasks) ?: $this->fail('No task was created.');
    }

    private function bodyOf(Task $task): string
    {
        return $task->getHttpRequest()?->getBody() ?: $task->getAppEngineHttpRequest()->getBody();
    }

    private function withoutDestination(string $body): string
    {
        $payload = json_decode($body, true);

        unset($payload['internal']['queue'], $payload['internal']['connection']);

        return json_encode($payload);
    }

    private function handle(Task $task, ?string $body = null, array $headers = []): TestResponse
    {
        return $this->call(
            method: 'POST',
            uri: route('cloud-tasks.handle-task'),
            server: [
                'HTTP_X_CLOUDTASKS_TASKNAME' => (string) str($task->getName())->after('/tasks/'),
                ...$headers,
            ],
            content: $body ?? $this->bodyOf($task),
        );
    }

    private function workJob(Task $task): void
    {
        putenv('CLOUD_TASKS_PAYLOAD='.$this->cloudRunPayloadOf($task));
        putenv('CLOUD_TASKS_TASK_NAME='.str($task->getName())->afterLast('/'));

        $this->artisan('cloud-tasks:work-job')->assertSuccessful();
    }

    private function cloudRunPayloadOf(Task $task): string
    {
        $body = json_decode($task->getHttpRequest()->getBody(), true);

        return collect($body['overrides']['containerOverrides'][0]['env'])
            ->pluck('value', 'name')['CLOUD_TASKS_PAYLOAD'];
    }
}
