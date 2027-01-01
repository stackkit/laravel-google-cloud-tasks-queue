<?php

declare(strict_types=1);

namespace Tests\Support;

class JobThatRunsTooLong extends BaseJob
{
    public $tries = 3;

    public $timeout = 1;

    public function handle(): void
    {
        while (true) {
            //
        }
    }
}
