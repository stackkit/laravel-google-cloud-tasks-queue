<?php

declare(strict_types=1);

namespace Tests;

use RuntimeException;
use Illuminate\Process\Pool;
use Tests\Support\StoreThatIsDown;
use Tests\Support\StoreWithoutLocks;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Tests\Support\StoreWithBrokenLocks;
use Illuminate\Queue\Events\QueueResumed;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\Attributes\TestWith;
use Google\Cloud\Tasks\V2\Queue as CloudQueue;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksApi;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksApiFake;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksConnector;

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

    #[Test]
    public function queue_paused_again_during_its_resume_resumes_later(): void
    {
        // Arrange
        $this->pauseAgainDuringFirstResume();
        Queue::pauseFor('my-cloudtasks-connection', 'barbequeue', 60);
        $this->travel(61)->seconds();
        $this->artisan('schedule:run');
        CloudTasksApi::assertQueuePaused(self::QUEUE);
        $this->travel(61)->seconds();

        // Act
        $this->artisan('schedule:run');

        // Assert
        CloudTasksApi::assertQueueNotPaused(self::QUEUE);
    }

    #[Test]
    public function queue_paused_for_a_while_during_a_pause_for_good_resumes_later(): void
    {
        // Arrange
        $this->pauseForAWhileDuringFirstPause();
        Queue::pause('my-cloudtasks-connection', 'barbequeue');
        CloudTasksApi::assertQueuePaused(self::QUEUE);
        $this->travel(61)->seconds();

        // Act
        $this->artisan('schedule:run');

        // Assert
        CloudTasksApi::assertQueueNotPaused(self::QUEUE);
    }

    #[Test]
    #[TestWith([60])]
    #[TestWith([null])]
    public function queue_resumed_by_hand_during_its_pause_is_not_paused(?int $seconds): void
    {
        // Arrange
        $this->resumeDuringFirstPause();

        // Act
        $this->pauseQueue($seconds);

        // Assert
        CloudTasksApi::assertQueueNotPaused(self::QUEUE);

        $this->pauseQueue($seconds);
        CloudTasksApi::assertQueuePaused(self::QUEUE);
    }

    #[Test]
    public function queue_resumed_by_hand_is_not_resumed_again(): void
    {
        // Arrange
        $resumed = 0;
        Event::listen(function (QueueResumed $event) use (&$resumed) {
            $resumed++;
        });
        Queue::pauseFor('my-cloudtasks-connection', 'barbequeue', 60);
        Queue::resume('my-cloudtasks-connection', 'barbequeue');
        CloudTasksApi::pause(self::QUEUE);
        $this->travel(61)->seconds();

        // Act
        $this->artisan('schedule:run');

        // Assert
        $this->assertSame(1, $resumed);
        CloudTasksApi::assertQueuePaused(self::QUEUE);
    }

    #[Test]
    public function queue_resumed_by_hand_while_the_scheduler_resumes_another_is_not_resumed_again(): void
    {
        // Arrange
        $resumed = [];
        Event::listen(function (QueueResumed $event) use (&$resumed) {
            $resumed[] = $event->queue;

            if ($event->queue === 'barbequeue') {
                Queue::resume('my-other-cloudtasks-connection', 'other-barbequeue');
            }
        });
        Queue::pauseFor('my-cloudtasks-connection', 'barbequeue', 60);
        Queue::pauseFor('my-other-cloudtasks-connection', 'other-barbequeue', 60);
        $this->travel(61)->seconds();

        // Act
        $this->artisan('schedule:run');

        // Assert
        $this->assertSame(['barbequeue', 'other-barbequeue'], $resumed);
    }

    #[Test]
    public function queue_whose_resume_by_hand_failed_resumes_at_the_next_run(): void
    {
        // Arrange
        $this->failFirstResume();
        Queue::pauseFor('my-cloudtasks-connection', 'barbequeue', 60);
        rescue(fn () => Queue::resume('my-cloudtasks-connection', 'barbequeue'), report: false);
        CloudTasksApi::assertQueuePaused(self::QUEUE);

        // Act
        $this->artisan('schedule:run');

        // Assert
        CloudTasksApi::assertQueueNotPaused(self::QUEUE);
    }

    #[Test]
    public function queue_paused_again_during_a_resume_by_hand_resumes_later(): void
    {
        // Arrange
        $this->pauseAgainDuringFirstResume();
        Queue::pauseFor('my-cloudtasks-connection', 'barbequeue', 60);
        Queue::resume('my-cloudtasks-connection', 'barbequeue');
        CloudTasksApi::assertQueuePaused(self::QUEUE);
        $this->travel(61)->seconds();

        // Act
        $this->artisan('schedule:run');

        // Assert
        CloudTasksApi::assertQueueNotPaused(self::QUEUE);
    }

    #[Test]
    public function queues_paused_at_the_same_moment_all_resume(): void
    {
        // Arrange
        $queues = ['mail', 'sms', 'push', 'export', 'import', 'search', 'chat', 'sync'];
        $this->pauseAtTheSameMoment($queues);
        $this->travel(61)->seconds();
        $resumed = [];
        Event::listen(function (QueueResumed $event) use (&$resumed) {
            $resumed[] = $event->queue;
        });

        // Act
        $this->artisan('schedule:run');

        // Assert
        $this->assertEqualsCanonicalizing($queues, $resumed);
    }

    #[Test]
    public function queues_with_equal_numbers_as_names_both_resume(): void
    {
        // Arrange
        Queue::pauseFor('my-cloudtasks-connection', '1', 60);
        Queue::pauseFor('my-cloudtasks-connection', '01', 60);
        $this->travel(61)->seconds();

        // Act
        $this->artisan('schedule:run');

        // Assert
        CloudTasksApi::assertQueueNotPaused(str_replace('barbequeue', '1', self::QUEUE));
        CloudTasksApi::assertQueueNotPaused(str_replace('barbequeue', '01', self::QUEUE));
    }

    #[Test]
    public function queue_resumes_on_a_cache_store_without_locks(): void
    {
        // Arrange
        $this->useCacheStoreWithoutLocks();
        Queue::pauseFor('my-cloudtasks-connection', 'barbequeue', 60);
        $this->travel(61)->seconds();

        // Act
        $this->artisan('schedule:run');

        // Assert
        CloudTasksApi::assertQueueNotPaused(self::QUEUE);
    }

    #[Test]
    public function queue_paused_for_a_while_resumes_after_a_cache_clear(): void
    {
        // Arrange
        Queue::pauseFor('my-cloudtasks-connection', 'barbequeue', 60);
        Queue::pauseFor('my-other-cloudtasks-connection', 'other-barbequeue', 60);
        Artisan::call('cache:clear');

        // Act
        $this->artisan('schedule:run');

        // Assert
        CloudTasksApi::assertQueueNotPaused(self::QUEUE);
        CloudTasksApi::assertQueueNotPaused(self::OTHER_QUEUE);
    }

    #[Test]
    public function queue_paused_for_good_after_a_while_stays_paused_after_a_cache_clear(): void
    {
        // Arrange
        Queue::pauseFor('my-cloudtasks-connection', 'barbequeue', 60);
        Queue::pause('my-cloudtasks-connection', 'barbequeue');
        Artisan::call('cache:clear');

        // Act
        $this->artisan('schedule:run');

        // Assert
        CloudTasksApi::assertQueuePaused(self::QUEUE);
    }

    #[Test]
    public function queue_stays_paused_when_another_cache_store_is_cleared(): void
    {
        // Arrange
        Queue::pauseFor('my-cloudtasks-connection', 'barbequeue', 60);
        Artisan::call('cache:clear array');

        // Act
        $this->artisan('schedule:run');

        // Assert
        CloudTasksApi::assertQueuePaused(self::QUEUE);
    }

    #[Test]
    public function another_cache_store_can_be_cleared_when_the_cache_is_down(): void
    {
        $this->useCacheStoreThatIsDown();

        $this->artisan('cache:clear array')->assertSuccessful();
    }

    #[Test]
    public function failed_resume_is_reported(): void
    {
        // Arrange
        Exceptions::fake();
        $this->failFirstResume();
        Queue::pauseFor('my-cloudtasks-connection', 'barbequeue', 60);
        $this->travel(61)->seconds();

        // Act
        $this->artisan('schedule:run');

        // Assert
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'UNAVAILABLE');
    }

    #[Test]
    public function schedule_runs_without_errors_when_the_cache_is_down(): void
    {
        // Arrange
        Exceptions::fake();
        $this->useCacheStoreThatIsDown();

        // Act
        $this->artisan('schedule:run')->assertSuccessful();

        // Assert
        Exceptions::assertNothingReported();
    }

    #[Test]
    public function scheduled_resume_has_a_name(): void
    {
        $this->artisan('schedule:list')
            ->expectsOutputToContain('Resume Cloud Tasks queues after pauseFor');
    }

    #[Test]
    public function queue_of_a_driver_with_another_name_resumes(): void
    {
        // Arrange
        $this->renameDriver('my-driver');
        Queue::pauseFor('my-cloudtasks-connection', 'barbequeue', 60);
        CloudTasksApi::assertQueuePaused(self::QUEUE);
        $this->travel(61)->seconds();

        // Act
        $this->artisan('schedule:run');

        // Assert
        CloudTasksApi::assertQueueNotPaused(self::QUEUE);
    }

    #[Test]
    public function queue_can_be_paused_and_resumed_when_the_cache_locks_are_broken(): void
    {
        // Arrange
        Exceptions::fake();
        $this->useCacheStoreWithBrokenLocks();

        // Act and assert
        Queue::pause('my-cloudtasks-connection', 'barbequeue');
        CloudTasksApi::assertQueuePaused(self::QUEUE);

        Queue::resume('my-cloudtasks-connection', 'barbequeue');
        CloudTasksApi::assertQueueNotPaused(self::QUEUE);

        Exceptions::assertNothingReported();
    }

    #[Test]
    public function queue_paused_for_a_while_can_be_paused_and_resumed_when_the_cache_locks_break(): void
    {
        // Arrange
        Exceptions::fake();
        $store = $this->useCacheStoreWithBrokenLocks();
        $store->broken = false;
        Queue::pauseFor('my-cloudtasks-connection', 'barbequeue', 60);
        CloudTasksApi::resume(self::QUEUE);
        $store->broken = true;

        // Act and assert
        Queue::pause('my-cloudtasks-connection', 'barbequeue');
        CloudTasksApi::assertQueuePaused(self::QUEUE);

        Queue::resume('my-cloudtasks-connection', 'barbequeue');
        CloudTasksApi::assertQueueNotPaused(self::QUEUE);

        Exceptions::assertReportedCount(2);
    }

    /**
     * @param  array<int, string>  $queues
     */
    private function pauseAtTheSameMoment(array $queues): void
    {
        $startAt = (string) (time() + 3);

        $processes = Process::pool(function (Pool $pool) use ($queues, $startAt) {
            foreach ($queues as $queue) {
                $pool->env([
                    'CACHE_PATH' => config('cache.stores.file.path'),
                    'START_AT' => $startAt,
                ])->command([PHP_BINARY, __DIR__.'/Support/pause-for.php', $queue]);
            }
        })->start()->wait();

        $this->assertTrue($processes->successful());
    }

    private function useCacheStoreWithoutLocks(): void
    {
        Cache::extend('without-locks', fn () => Cache::repository(new StoreWithoutLocks));

        config([
            'cache.stores.without-locks' => ['driver' => 'without-locks'],
            'cache.default' => 'without-locks',
        ]);
    }

    private function useCacheStoreWithBrokenLocks(): StoreWithBrokenLocks
    {
        $store = new StoreWithBrokenLocks;
        Cache::extend('broken-locks', fn () => Cache::repository($store));

        config([
            'cache.stores.broken-locks' => ['driver' => 'broken-locks'],
            'cache.default' => 'broken-locks',
        ]);

        return $store;
    }

    private function renameDriver(string $name): void
    {
        Queue::addConnector($name, fn () => new CloudTasksConnector);

        config([
            'queue.connections.my-cloudtasks-connection.driver' => $name,
            'queue.connections.my-other-cloudtasks-connection.driver' => $name,
        ]);
    }

    private function useCacheStoreThatIsDown(): void
    {
        Cache::extend('down', fn () => Cache::repository(new StoreThatIsDown));

        config([
            'cache.stores.down' => ['driver' => 'down'],
            'cache.default' => 'down',
        ]);
    }

    private function pauseForAWhileDuringFirstPause(): void
    {
        CloudTasksApi::swap(new class extends CloudTasksApiFake
        {
            private bool $pausedForAWhile = false;

            public function pause(string $queue): CloudQueue
            {
                if (! $this->pausedForAWhile) {
                    $this->pausedForAWhile = true;

                    Queue::pauseFor('my-cloudtasks-connection', 'barbequeue', 60);
                }

                return parent::pause($queue);
            }
        });
    }

    private function pauseQueue(?int $seconds): void
    {
        if ($seconds === null) {
            Queue::pause('my-cloudtasks-connection', 'barbequeue');

            return;
        }

        Queue::pauseFor('my-cloudtasks-connection', 'barbequeue', $seconds);
    }

    private function resumeDuringFirstPause(): void
    {
        CloudTasksApi::swap(new class extends CloudTasksApiFake
        {
            private bool $resumed = false;

            public function pause(string $queue): CloudQueue
            {
                if (! $this->resumed) {
                    $this->resumed = true;

                    Queue::resume('my-cloudtasks-connection', 'barbequeue');
                }

                return parent::pause($queue);
            }
        });
    }

    private function pauseAgainDuringFirstResume(): void
    {
        CloudTasksApi::swap(new class extends CloudTasksApiFake
        {
            private bool $pausedAgain = false;

            public function resume(string $queue): CloudQueue
            {
                $resumed = parent::resume($queue);

                if (! $this->pausedAgain) {
                    $this->pausedAgain = true;

                    Queue::pauseFor('my-cloudtasks-connection', 'barbequeue', 60);
                }

                return $resumed;
            }
        });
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
