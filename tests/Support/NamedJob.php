<?php

declare(strict_types=1);

namespace Tests\Support;

class NamedJob extends BaseJob
{
    public function __construct(public string $name) {}

    public function displayName(): string
    {
        return $this->name;
    }

    public function handle(): void {}
}
