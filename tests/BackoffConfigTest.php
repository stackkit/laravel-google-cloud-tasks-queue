<?php

declare(strict_types=1);

namespace Tests;

use Tests\Support\FailingJob;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksApi;

class BackoffConfigTest extends TestCase
{
    #[Test]
    #[TestWith([123, 123, 123])]
    #[TestWith(['1,5,10', 1, 5])]
    #[TestWith([[1, 5, 10], 1, 5])]
    public function the_handler_releases_with_the_backoff_of_the_connection_config(mixed $backoff, int $first, int $second): void
    {
        // Arrange
        Carbon::setTestNow(now()->addDay());
        CloudTasksApi::fake();
        $this->setConfigValue('backoff', $backoff);

        // Act
        $released = $this->dispatch(new FailingJob)->runAndGetReleasedJob();

        // Assert
        $this->assertScheduledIn($first);

        // Act
        $released->run();

        // Assert
        $this->assertScheduledIn($second);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    #[Test]
    #[TestWith([123, 123])]
    #[TestWith(['1,5,10', 1])]
    #[TestWith([[1, 5, 10], 1])]
    public function the_cloud_run_job_releases_with_the_backoff_of_the_connection_config(mixed $backoff, int $first): void
    {
        // Arrange
        Carbon::setTestNow(now()->addDay());
        CloudTasksApi::fake();
        $this->setConfigValue('backoff', $backoff);
        $this->setEnvVars($this->payloadOf(new FailingJob));

        // Act
        $this->artisan('cloud-tasks:work-job')->assertSuccessful();

        // Assert
        $this->assertScheduledIn($first);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    private function assertScheduledIn(int $seconds): void
    {
        $scheduledAt = end($this->createdTasks)->getScheduleTime()?->getSeconds();

        $this->assertSame(now()->getTimestamp() + $seconds, $scheduledAt);
    }

    private function payloadOf(object $job): string
    {
        $this->dispatch($job);

        $task = end($this->createdTasks);

        return base64_encode($task->getHttpRequest()->getBody());
    }

    private function setEnvVars(string $payload): void
    {
        putenv('CLOUD_TASKS_PAYLOAD='.$payload);
        putenv('CLOUD_TASKS_TASK_NAME=test-task-name');
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        putenv('CLOUD_TASKS_PAYLOAD');
        putenv('CLOUD_TASKS_TASK_NAME');
    }
}
