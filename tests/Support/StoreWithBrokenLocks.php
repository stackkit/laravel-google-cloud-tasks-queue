<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;
use Illuminate\Cache\ArrayStore;

class StoreWithBrokenLocks extends ArrayStore
{
    public bool $broken = true;

    public function lock($name, $seconds = 0, $owner = null)
    {
        if ($this->broken) {
            throw new RuntimeException('No lock table');
        }

        return parent::lock($name, $seconds, $owner);
    }
}
