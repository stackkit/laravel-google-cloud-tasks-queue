<?php

declare(strict_types=1);

namespace Tests\Support;

use Symfony\Component\ErrorHandler\Error\FatalError;

class JobThatCrashes extends BaseJob
{
    public $tries = 3;

    public function handle(): void
    {
        report(new FatalError('Allowed memory size of 134217728 bytes exhausted', 0, [
            'file' => __FILE__,
            'line' => __LINE__,
        ]));
    }
}
