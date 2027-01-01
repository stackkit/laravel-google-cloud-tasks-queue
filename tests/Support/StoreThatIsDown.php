<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;
use Illuminate\Cache\ArrayStore;

class StoreThatIsDown extends ArrayStore
{
    public function get($key)
    {
        if ($key === 'illuminate:schedule:paused') {
            return null;
        }

        throw new RuntimeException('Connection refused');
    }
}
