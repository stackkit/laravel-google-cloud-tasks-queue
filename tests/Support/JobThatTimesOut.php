<?php

declare(strict_types=1);

namespace Tests\Support;

use Symfony\Component\ErrorHandler\Error\FatalError;

class JobThatTimesOut extends BaseJob
{
    public $tries = 3;

    public $timeout = 3;

    public function handle()
    {
        report(new FatalError('Maximum execution time of 3 seconds exceeded', 0, [
            'type' => E_ERROR,
            'message' => 'Maximum execution time of 3 seconds exceeded',
            'file' => __FILE__,
            'line' => __LINE__,
        ]));
    }

    public function failed()
    {
        event(new JobOutput('JobThatTimesOut:failed'));
    }
}
