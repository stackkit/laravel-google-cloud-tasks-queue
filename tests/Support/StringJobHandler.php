<?php

declare(strict_types=1);

namespace Tests\Support;

class StringJobHandler
{
    public function run($job, array $data): void
    {
        event(new JobOutput('StringJobHandler:'.$data['name']));

        $job->delete();
    }
}
