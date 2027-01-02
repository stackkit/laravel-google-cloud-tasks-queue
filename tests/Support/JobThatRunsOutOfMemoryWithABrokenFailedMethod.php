<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

class JobThatRunsOutOfMemoryWithABrokenFailedMethod extends JobThatRunsOutOfMemory
{
    public function failed(): void
    {
        throw new RuntimeException('The failed method is broken');
    }
}
