<?php

declare(strict_types=1);

namespace Tests;

use RuntimeException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Support\Facades\Artisan;
use Google\Cloud\Tasks\V2\Queue as CloudQueue;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksApi;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksApiFake;

class PauseResumeQueueTest extends TestCase
{
    private const QUEUE = 'projects/my-test-project/locations/europe-west6/queues/barbequeue';

    private const OTHER_QUEUE = 'projects/other-my-test-project/locations/europe-west6/queues/other-barbequeue';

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

    #[Test]
    public function queue_whose_resume_failed_resumes_at_the_next_run(): void
    {
        // Arrange
        $this->failFirstResume();
        Queue::pauseFor('my-cloudtasks-connection', 'barbequeue', 60);
        $this->travel(61)->seconds();
        $this->artisan('schedule:run');
        $this->travel(60)->seconds();

        // Act
        $this->artisan('schedule:run');

        // Assert
        CloudTasksApi::assertQueueNotPaused(self::QUEUE);
    }

    #[Test]
    public function failed_resume_does_not_stop_the_other_queues(): void
    {
        // Arrange
        $this->failFirstResume();
        Queue::pauseFor('my-cloudtasks-connection', 'barbequeue', 60);
        Queue::pauseFor('my-other-cloudtasks-connection', 'other-barbequeue', 60);
        $this->travel(61)->seconds();

        // Act
        $this->artisan('schedule:run');

        // Assert
        CloudTasksApi::assertQueuePaused(self::QUEUE);
        CloudTasksApi::assertQueueNotPaused(self::OTHER_QUEUE);
    }

    private function failFirstResume(): void
    {
        CloudTasksApi::swap(new class extends CloudTasksApiFake
        {
            private bool $failed = false;

            public function resume(string $queue): CloudQueue
            {
                if ($this->failed) {
                    return parent::resume($queue);
                }

                $this->failed = true;

                throw new RuntimeException('UNAVAILABLE');
            }
        });
    }
}
