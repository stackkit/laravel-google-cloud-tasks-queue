<?php

declare(strict_types=1);

namespace Tests\Support;

class FailingJobWithOneTryAndOneException extends FailingJob
{
    public $tries = 1;

    public $maxExceptions = 1;
}
