<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Contracts\Queue\ShouldQueue;

final readonly class ReadonlyJob implements ShouldQueue
{
    public function handle(): void
    {
        event(new JobOutput('ReadonlyJob:success'));
    }
}
