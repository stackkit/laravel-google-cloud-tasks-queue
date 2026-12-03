<?php

declare(strict_types=1);

namespace Tests\Support;

use Symfony\Component\ErrorHandler\Error\FatalError;

class JobThatHitsTheTimeLimit extends BaseJob
{
    public $tries = 3;

    public function handle()
    {
        report(new FatalError('Maximum execution time of 30 seconds exceeded', 500, [
            'file' => __FILE__,
            'line' => __LINE__,
        ]));
    }
}
