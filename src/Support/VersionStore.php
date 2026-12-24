<?php

namespace Kalimulhaq\Rememberry\Support;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Str;

/**
 * Keeps one version token per namespace, so a namespace can be invalidated without cache tags.
 *
 * - The token is part of every key in the namespace. A new token makes the old entries
 *   unreachable, and they expire by their own windows.
 * - A bump writes a new random token. It never increments, because an increment of a missing
 *   key stores nothing on the database cache store.
 * - A missing token is created, never read as a fixed default. If the store drops the token,
 *   the namespace starts a new generation and old entries do not come back.
 */
class VersionStore
{
    public function __construct(protected Repository $cache, protected string $prefix) {}

    public function get(string $namespace): string
    {
        $key = $this->key($namespace);
        $token = $this->cache->get($key);

        if (is_string($token)) {
            return $token;
        }

        // `add` keeps the first token when two calls race, so both read the same one.
        $this->cache->add($key, $this->newToken());

        return (string) ($this->cache->get($key) ?? $this->newToken());
    }

    public function bump(string $namespace): void
    {
        $this->cache->forever($this->key($namespace), $this->newToken());
    }

    protected function key(string $namespace): string
    {
        return $this->prefix.':version:'.$namespace;
    }

    protected function newToken(): string
    {
        return Str::random(16);
    }
}
