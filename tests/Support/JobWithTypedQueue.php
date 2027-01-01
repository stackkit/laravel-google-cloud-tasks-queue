<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Contracts\Queue\ShouldQueue;

class JobWithTypedQueue implements ShouldQueue
{
    public string $queue;

    public function handle(): void
    {
        event(new JobOutput('JobWithTypedQueue:'.$this->queue));
    }
}
