<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

class JobThatDeletesItsUser extends BaseJob
{
    public $tries = 3;

    public $deleteWhenMissingModels = true;

    public function __construct(public User $user) {}

    public function handle(): void
    {
        $this->user->delete();

        throw new RuntimeException('mail server down');
    }
}
