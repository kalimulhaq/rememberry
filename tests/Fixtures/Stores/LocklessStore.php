<?php

namespace Kalimulhaq\Rememberry\Tests\Fixtures\Stores;

use Illuminate\Cache\TaggableStore;

/**
 * A minimal store that does not implement `LockProvider`, like a custom store without locks.
 *
 * It keeps values in memory and ignores expiry, which is enough for the lock-free read path.
 */
class LocklessStore extends TaggableStore
{
    /** @var array<string, mixed> */
    protected array $values = [];

    public function get($key)
    {
        return $this->values[$key] ?? null;
    }

    public function many(array $keys)
    {
        $result = [];

        foreach ($keys as $key) {
            $result[$key] = $this->get($key);
        }

        return $result;
    }

    public function put($key, $value, $seconds)
    {
        $this->values[$key] = $value;

        return true;
    }

    public function putMany(array $values, $seconds)
    {
        foreach ($values as $key => $value) {
            $this->put($key, $value, $seconds);
        }

        return true;
    }

    public function increment($key, $value = 1)
    {
        return $this->values[$key] = ((int) ($this->values[$key] ?? 0)) + $value;
    }

    public function decrement($key, $value = 1)
    {
        return $this->increment($key, $value * -1);
    }

    public function forever($key, $value)
    {
        return $this->put($key, $value, 0);
    }

    public function touch($key, $seconds)
    {
        return array_key_exists($key, $this->values);
    }

    public function forget($key)
    {
        unset($this->values[$key]);

        return true;
    }

    public function flush()
    {
        $this->values = [];

        return true;
    }

    public function getPrefix()
    {
        return '';
    }
}
