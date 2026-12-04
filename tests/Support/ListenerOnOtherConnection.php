<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Contracts\Queue\ShouldQueue;

class ListenerOnOtherConnection implements ShouldQueue
{
    public $connection = 'my-other-cloudtasks-connection';

    public function handle(UserCreated $event): void
    {
        event(new JobOutput('ListenerOnOtherConnection:success'));
    }
}
