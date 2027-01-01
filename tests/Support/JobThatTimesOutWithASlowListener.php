<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\Event;
use Illuminate\Queue\Events\JobTimedOut;

class JobThatTimesOutWithASlowListener extends JobThatRunsTooLong
{
    public function handle(): void
    {
        Event::listen(JobTimedOut::class, function () {
            $end = microtime(true) + 4;

            while (microtime(true) < $end) {
                //
            }
        });

        parent::handle();
    }
}
