<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;

class EncryptedUserJob extends BaseJob implements ShouldBeEncrypted
{
    public $deleteWhenMissingModels = true;

    public function __construct(protected User $user) {}

    public function handle(): void
    {
        event(new JobOutput('EncryptedUserJob:'.$this->user->name));
    }
}
