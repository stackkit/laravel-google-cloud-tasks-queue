<?php

declare(strict_types=1);

namespace Stackkit\LaravelGoogleCloudTasksQueue;

use Closure;
use Throwable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Contracts\Cache\LockProvider;

class ExpiringPauses
{
    private const KEY = 'cloud-tasks:expiring-pauses';

    public static function add(string $connection, string $queue): void
    {
        $pause = [$connection, $queue];

        self::oneAtATime(function () use ($pause) {
            self::save([...self::allExcept($pause), $pause]);
        });
    }

    /**
     * @param  array{string, string}  $pause
     */
    public static function forget(array $pause): void
    {
        self::oneAtATime(function () use ($pause) {
            if (self::isPaused($pause)) {
                return;
            }

            self::save(self::allExcept($pause));
        });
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
        foreach (rescue(fn () => self::all(), [], report: false) as $pause) {
            if (! rescue(fn () => self::hasExpired($pause), false, report: false)) {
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

    private static function oneAtATime(Closure $change): void
    {
        if (! Cache::getStore() instanceof LockProvider) {
            $change();

            return;
        }

        Cache::lock(self::KEY.':lock', 10)->block(5, $change);
    }

    /**
     * @param  array<int, array{string, string}>  $pauses
     */
    private static function save(array $pauses): void
    {
        Cache::forever(self::KEY, $pauses);
    }

    /**
     * @param  array{string, string}  $pause
     * @return array<int, array{string, string}>
     */
    private static function allExcept(array $pause): array
    {
        return array_values(array_filter(
            self::all(),
            fn (array $other) => $other !== $pause,
        ));
    }

    /**
     * @param  array{string, string}  $pause
     */
    private static function hasExpired(array $pause): bool
    {
        if (! in_array($pause, self::all(), true)) {
            return false;
        }

        return ! self::isPaused($pause);
    }

    /**
     * @param  array{string, string}  $pause
     */
    private static function isPaused(array $pause): bool
    {
        $manager = self::manager();

        if (! method_exists($manager, 'isPaused')) {
            return false;
        }

        return $manager->isPaused(...$pause);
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
