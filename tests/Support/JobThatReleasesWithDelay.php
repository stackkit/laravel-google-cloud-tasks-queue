<?php

declare(strict_types=1);

namespace Tests\Support;

class JobThatReleasesWithDelay extends BaseJob
{
    public $tries = 3;

    public function __construct(private mixed $releaseDelay) {}

    public function handle()
    {
        $this->release($this->releaseDelay);
    }
}
