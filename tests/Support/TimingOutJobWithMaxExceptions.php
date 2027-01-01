<?php

declare(strict_types=1);

namespace Tests\Support;

use Symfony\Component\ErrorHandler\Error\FatalError;

class TimingOutJobWithMaxExceptions extends SimpleJob
{
    public $tries = 25;

    public $maxExceptions = 2;

    public function handle()
    {
        report(new FatalError('Maximum execution time of 30 seconds exceeded', 500, [
            'file' => __FILE__,
            'line' => __LINE__,
        ]));
    }
}
