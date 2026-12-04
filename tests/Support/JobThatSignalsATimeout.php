<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Queue\Events\JobTimedOut;

class JobThatSignalsATimeout extends BaseJob
{
    public function handle(): void
    {
        event(new JobTimedOut($this->job->getConnectionName(), $this->job));
    }
}
