<?php

declare(strict_types=1);

namespace Tests\Support;

class FailingJobWithMaxExceptions extends FailingJob
{
    public $tries = 25;

    public $maxExceptions = 3;
}
