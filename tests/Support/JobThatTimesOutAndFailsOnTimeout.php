<?php

declare(strict_types=1);

namespace Tests\Support;

class JobThatTimesOutAndFailsOnTimeout extends JobThatTimesOut
{
    public $tries = 1;

    public $failOnTimeout = true;
}
