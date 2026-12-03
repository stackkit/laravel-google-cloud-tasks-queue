<?php

declare(strict_types=1);

namespace Stackkit\LaravelGoogleCloudTasksQueue;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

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
        $pauses = self::all();
        $expired = array_filter($pauses, fn (array $pause) => ! Queue::isPaused(...$pause));

        Cache::forever(self::KEY, array_values(array_diff_key($pauses, $expired)));

        foreach ($expired as [$connection, $queue]) {
            Queue::resume($connection, $queue);
        }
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
