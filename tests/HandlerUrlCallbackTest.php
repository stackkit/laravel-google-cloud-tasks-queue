<?php

declare(strict_types=1);

namespace Tests;

use Override;
use Tests\Support\User;
use Tests\Support\FailingJob;
use Google\Cloud\Tasks\V2\Task;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\EncryptedFailingJob;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\JobThatDeletesItsUser;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksApi;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksQueue;

class HandlerUrlCallbackTest extends TestCase
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        CloudTasksApi::fake();
    }

    #[Override]
    protected function tearDown(): void
    {
        CloudTasksQueue::forgetHandlerUrlCallback();

        parent::tearDown();
    }

    #[Test]
    public function the_handler_url_callback_gets_the_users_job_on_release()
    {
        // Arrange
        $seen = [];
        CloudTasksQueue::configureHandlerUrlUsing(static function (FailingJob $job) use (&$seen) {
            $seen[] = $job;

            return 'https://example.com/my-url';
        });
        $dispatched = $this->dispatch(new FailingJob);

        // Act
        $response = $this->handle($dispatched);

        // Assert
        $response->assertOk();
        $this->assertCount(2, $this->createdTasks);
        $this->assertCount(2, $seen);
        $this->assertSame('https://example.com/my-url', $this->lastTask()->getHttpRequest()->getUrl());
    }

    #[Test]
    public function the_handler_url_callback_gets_null_when_the_job_cannot_be_restored()
    {
        // Arrange
        $seen = [];
        CloudTasksQueue::configureHandlerUrlUsing(static function (?object $job) use (&$seen) {
            $seen[] = $job;

            return 'https://example.com/my-url';
        });
        $user = User::create(['name' => 'John', 'email' => 'john@example.com', 'password' => 'secret']);
        $dispatched = $this->dispatch(new JobThatDeletesItsUser($user));

        // Act
        $response = $this->handle($dispatched);

        // Assert
        $response->assertOk();
        $this->assertCount(2, $this->createdTasks);
        $this->assertNull(end($seen));
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    #[Test]
    public function the_handler_url_callback_gets_the_users_job_on_release_of_an_encrypted_job()
    {
        // Arrange
        $seen = [];
        CloudTasksQueue::configureHandlerUrlUsing(static function (EncryptedFailingJob $job) use (&$seen) {
            $seen[] = $job;

            return 'https://example.com/my-url';
        });
        $dispatched = $this->dispatch(new EncryptedFailingJob);

        // Act
        $response = $this->handle($dispatched);

        // Assert
        $response->assertOk();
        $this->assertCount(2, $seen);
        $this->assertSame('https://example.com/my-url', $this->lastTask()->getHttpRequest()->getUrl());
    }

    #[Test]
    public function the_handler_url_callback_gets_the_users_job_on_queue_retry()
    {
        // Arrange
        $seen = [];
        CloudTasksQueue::configureHandlerUrlUsing(static function (FailingJob $job) use (&$seen) {
            $seen[] = $job;

            return 'https://example.com/my-url';
        });
        $dispatched = $this->dispatch(new FailingJob);
        app('queue.failer')->log('my-cloudtasks-connection', 'barbequeue', $dispatched->payload, new \Exception('x'));

        // Act
        Artisan::call('queue:retry', ['id' => ['all']]);

        // Assert
        $this->assertCount(2, $seen);
        $this->assertContainsOnlyInstancesOf(FailingJob::class, $seen);
        $this->assertSame('https://example.com/my-url', $this->lastTask()->getHttpRequest()->getUrl());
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

    private function lastTask(): Task
    {
        return end($this->createdTasks);
    }
}
