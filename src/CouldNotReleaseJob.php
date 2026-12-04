<?php

declare(strict_types=1);

namespace Stackkit\LaravelGoogleCloudTasksQueue;

use Throwable;
use RuntimeException;

class CouldNotReleaseJob extends RuntimeException
{
    public static function because(Throwable $previous): self
    {
        return new self('Could not release the job: '.$previous->getMessage(), previous: $previous);
    }
}
