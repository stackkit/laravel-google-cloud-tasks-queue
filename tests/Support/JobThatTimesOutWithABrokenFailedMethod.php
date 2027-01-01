<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

class JobThatTimesOutWithABrokenFailedMethod extends JobThatRunsTooLong
{
    public $tries = 1;

    public function failed(): void
    {
        throw new RuntimeException('The failed method is broken');
    }
}
