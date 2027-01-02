<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Contracts\Queue\ShouldQueue;

final readonly class ReadonlyJobOnHighQueue implements ShouldQueue
{
    public function __construct(public string $queue = 'high')
    {
        //
    }

    public function handle(): void
    {
        event(new JobOutput('ReadonlyJobOnHighQueue:success'));
    }
}
