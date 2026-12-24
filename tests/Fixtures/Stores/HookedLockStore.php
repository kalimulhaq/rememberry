<?php

namespace Kalimulhaq\Rememberry\Tests\Fixtures\Stores;

use Closure;
use Illuminate\Cache\ArrayLock;
use Illuminate\Cache\ArrayStore;

/**
 * An array store whose lock can run code right before it waits, to act as "another request".
 *
 * Real concurrency cannot be tested in one process. The hook runs once, before the first
 * caller takes the lock, so it can store the value the way a faster request would have.
 */
class HookedLockStore extends ArrayStore
{
    public ?Closure $beforeLock = null;

    /** @var array<int, string> */
    public array $lockNames = [];

    /** @var array<int, int> */
    public array $lockSeconds = [];

    public function lock($name, $seconds = 0, $owner = null)
    {
        $this->lockNames[] = $name;
        $this->lockSeconds[] = (int) $seconds;

        return new class($this, $name, $seconds, $owner) extends ArrayLock
        {
            public function block($seconds, $callback = null)
            {
                $hook = $this->store->beforeLock;
                $this->store->beforeLock = null;

                if ($hook) {
                    $hook();
                }

                return parent::block($seconds, $callback);
            }
        };
    }
}
