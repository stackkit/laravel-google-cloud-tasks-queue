<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Contracts\Queue\ShouldQueue;

class DelayedListenerOnHighQueue implements ShouldQueue
{
    public $queue = 'high';

    public $delay = 10;

    public function handle(UserCreated $event): void
    {
        event(new JobOutput('DelayedListenerOnHighQueue:success'));
    }
}
