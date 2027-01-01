<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Contracts\Queue\ShouldQueue;

class JobWithoutQueueProperty implements ShouldQueue
{
    public function handle(): void
    {
        event(new JobOutput('JobWithoutQueueProperty:'.$this->queue));
    }
}
