<?php

declare(strict_types=1);

namespace Tests\Support;

use Error;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;

class EncryptedFailingJob extends BaseJob implements ShouldBeEncrypted
{
    public $tries = 3;

    public function handle()
    {
        throw new Error('simulating a failing job');
    }
}
