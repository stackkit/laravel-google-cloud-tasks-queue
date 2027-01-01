<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

class JobThatRunsOutOfMemory extends BaseJob
{
    public $tries = 1;

    public function handle(): void
    {
        DB::transaction(function () {
            $output = '';

            while (true) {
                $output .= str_repeat('x', 1024 * 1024);
            }
        });
    }
}
