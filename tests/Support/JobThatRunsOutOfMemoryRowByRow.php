<?php

declare(strict_types=1);

namespace Tests\Support;

class JobThatRunsOutOfMemoryRowByRow extends BaseJob
{
    public $tries = 1;

    public function handle(): void
    {
        $rows = [];

        while (true) {
            $rows[] = array_map(fn () => str_repeat('x', 200), range(1, 20));
        }
    }
}
