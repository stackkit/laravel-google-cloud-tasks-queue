<?php

declare(strict_types=1);

namespace Tests;

use Closure;
use Override;
use DateInterval;
use DateTimeImmutable;
use Carbon\CarbonInterval;
use Google\Cloud\Tasks\V2\Task;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\JobThatReleasesWithDelay;
use Tests\Support\QueueThatReleasesInSeconds;
use PHPUnit\Framework\Attributes\DataProvider;
use Google\Cloud\Tasks\V2\Client\CloudTasksClient;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksApi;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksQueue;
use Stackkit\LaravelGoogleCloudTasksQueue\Events\JobReleased;

class ReleaseDelayTest extends TestCase
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        CloudTasksApi::fake();
    }

    /**
     * @return array<string, array{0: Closure, 1: int}>
     */
    public static function delays(): array
    {
        return [
            'int' => [fn () => 5, 5],
            'float' => [fn () => 5.9, 5],
            'DateInterval' => [fn () => new DateInterval('PT5S'), 5],
            'CarbonInterval' => [fn () => CarbonInterval::seconds(5), 5],
            'DateTimeInterface' => [fn () => new DateTimeImmutable('+5 seconds'), 5],
        ];
    }

    #[Test]
    #[DataProvider('delays')]
    public function a_job_can_release_itself_with_any_delay_laravel_allows(Closure $delay, int $seconds)
    {
        // Arrange
        Event::fake(JobReleased::class);
        $dispatched = $this->dispatch(new JobThatReleasesWithDelay($delay()));
        $now = time();

        // Act
        $response = $this->handle($dispatched);

        // Assert
        $response->assertOk();
        $this->assertCount(2, $this->createdTasks);
        $this->assertEqualsWithDelta($now + $seconds, $this->lastTask()->getScheduleTime()->getSeconds(), 1);
        Event::assertDispatched(JobReleased::class, fn (JobReleased $event) => abs($event->delay - $seconds) <= 1);
    }

    #[Test]
    public function an_app_can_override_release_with_a_delay_in_seconds()
    {
        // Arrange
        $config = config('queue.connections.my-cloudtasks-connection');

        // Act
        $queue = new QueueThatReleasesInSeconds($config, app(CloudTasksClient::class));

        // Assert
        $this->assertInstanceOf(CloudTasksQueue::class, $queue);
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
