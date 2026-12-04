<?php

declare(strict_types=1);

namespace Tests\Support;

use Exception;

class JobThatDeletesItselfAndFails extends BaseJob
{
    public $tries = 3;

    public function handle()
    {
        $this->delete();

        throw new Exception('Deleted, then failed');
    }
}
