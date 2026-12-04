<?php

declare(strict_types=1);

namespace Tests\Support;

use Error;
use Illuminate\Contracts\Queue\ShouldQueue;

class FailingListenerWithMaxExceptions implements ShouldQueue
{
    public $tries = 25;

    public $maxExceptions = 3;

    public function handle(): void
    {
        event(new JobOutput('FailingListener:running'));
        throw new Error('simulating a failing listener');
    }

    public function failed(): void
    {
        event(new JobOutput('FailingListener:failed'));
    }
}
