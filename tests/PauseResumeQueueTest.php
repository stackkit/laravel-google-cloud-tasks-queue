<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Support\Facades\Artisan;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksApi;

class PauseResumeQueueTest extends TestCase
{
    private const QUEUE = 'projects/my-test-project/locations/europe-west6/queues/barbequeue';

    protected function setUp(): void
    {
        parent::setUp();

        if (version_compare(app()->version(), '12.0.0', '<')) {
            $this->markTestSkipped('This feature only exists in Laravel 12 and up.');
        }

        Cache::flush();
        CloudTasksApi::fake();
    }

    #[Test]
    public function queue_can_be_paused(): void
    {
        Artisan::call('queue:pause my-cloudtasks-connection:barbequeue');

        CloudTasksApi::assertQueuePaused(self::QUEUE);
    }

    #[Test]
    public function queue_can_be_resumed(): void
    {
        Artisan::call('queue:pause my-cloudtasks-connection:barbequeue');
        CloudTasksApi::assertQueuePaused(self::QUEUE);

        Artisan::call('queue:continue my-cloudtasks-connection:barbequeue');
        CloudTasksApi::assertQueueNotPaused(self::QUEUE);
    }

    #[Test]
    public function queue_paused_for_a_while_resumes_after_it(): void
    {
        // Arrange
        Queue::pauseFor('my-cloudtasks-connection', 'barbequeue', 60);
        $this->travel(61)->seconds();

        // Act
        $this->artisan('schedule:run');

        // Assert
        CloudTasksApi::assertQueueNotPaused(self::QUEUE);
    }

    #[Test]
    public function queue_paused_for_no_time_resumes(): void
    {
        // Arrange
        Queue::pauseFor('my-cloudtasks-connection', 'barbequeue', 0);

        // Act
        $this->artisan('schedule:run');

        // Assert
        CloudTasksApi::assertQueueNotPaused(self::QUEUE);
    }

    #[Test]
    public function queue_paused_for_a_while_stays_paused_during_it(): void
    {
        // Arrange
        Queue::pauseFor('my-cloudtasks-connection', 'barbequeue', 60);
        $this->travel(30)->seconds();

        // Act
        $this->artisan('schedule:run');

        // Assert
        CloudTasksApi::assertQueuePaused(self::QUEUE);
    }

    #[Test]
    public function queue_paused_for_good_after_a_while_stays_paused(): void
    {
        // Arrange
        Queue::pauseFor('my-cloudtasks-connection', 'barbequeue', 60);
        Queue::pause('my-cloudtasks-connection', 'barbequeue');
        $this->travel(61)->seconds();

        // Act
        $this->artisan('schedule:run');

        // Assert
        CloudTasksApi::assertQueuePaused(self::QUEUE);
    }
}
