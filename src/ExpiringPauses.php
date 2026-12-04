<?php

declare(strict_types=1);

namespace Stackkit\LaravelGoogleCloudTasksQueue;

use Throwable;
use Illuminate\Support\Facades\Cache;

class ExpiringPauses
{
    private const KEY = 'cloud-tasks:expiring-pauses';

    public static function add(string $connection, string $queue): void
    {
        $pauses = [...self::all(), [$connection, $queue]];

        Cache::forever(self::KEY, array_values(array_unique($pauses, SORT_REGULAR)));
    }

    public static function resumeExpired(): void
    {
        $manager = self::manager();

        if (! method_exists($manager, 'isPaused') || ! method_exists($manager, 'resume')) {
            return;
        }

        // We only want to forget a pause once its queue is resumed at Google, so a
        // failed resume stays in the list and is tried again at the next run. One
        // failing queue must not keep us from resuming the other ones either.
        foreach (self::all() as $pause) {
            if ($manager->isPaused(...$pause)) {
                continue;
            }

            try {
                $manager->resume(...$pause);
            } catch (Throwable $e) {
                report($e);

                continue;
            }

            self::forget($pause);
        }
    }

    /**
     * @param  array{string, string}  $pause
     */
    private static function forget(array $pause): void
    {
        // We read the list again before we save it, since we forget one
        // pause at a time and a new pause may have come in meanwhile.
        $pauses = array_filter(self::all(), fn (array $other) => $other !== $pause);

        Cache::forever(self::KEY, array_values($pauses));
    }

    private static function manager(): object
    {
        return app('queue');
    }

    /**
     * @return array<int, array{string, string}>
     */
    private static function all(): array
    {
        /** @var array<int, array{string, string}> */
        return Cache::get(self::KEY, []);
    }
}
