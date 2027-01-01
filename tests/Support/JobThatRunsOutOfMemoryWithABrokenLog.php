<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;
use Illuminate\Support\Facades\Log;

class JobThatRunsOutOfMemoryWithABrokenLog extends JobThatRunsOutOfMemory
{
    public function handle(): void
    {
        Log::listen(fn () => throw new RuntimeException('The log is broken'));

        parent::handle();
    }
}
