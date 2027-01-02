<?php

declare(strict_types=1);

namespace Tests\Support;

class JobThatTimesOutWithShutdownFunctions extends JobThatRunsTooLong
{
    public $tries = 1;

    public function __construct(private string $log) {}

    public function handle(): void
    {
        register_shutdown_function($this->write(...), 'flushed ');
        register_shutdown_function('register_shutdown_function', $this->write(...), 'flushed last');

        parent::handle();
    }

    private function write(string $line): void
    {
        file_put_contents($this->log, $line, FILE_APPEND);
    }
}
