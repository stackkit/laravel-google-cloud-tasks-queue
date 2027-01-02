<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Contracts\Queue\ShouldQueue;

class JobWithPrivateQueue implements ShouldQueue
{
    private string $queue = 'high';

    public function handle(): void
    {
        event(new JobOutput('JobWithPrivateQueue:success'));
    }
}
