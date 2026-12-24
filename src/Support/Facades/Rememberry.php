<?php

namespace Kalimulhaq\Rememberry\Support\Facades;

use Closure;
use Illuminate\Support\Facades\Facade;

/**
 * @method static mixed remember(string $namespace, array<int|string, mixed> $parts, Closure $callback, bool $shared = false, int|null $fresh = null, int|null $stale = null, bool|null $cacheNull = null) Return the cached result of the callback, computing it when it is missing or past its windows.
 * @method static void bump(string $namespace) Start new entries for one namespace. The old entries are left to expire.
 * @method static bool enabled() Whether the cache is on. When it is off, remember() only runs the callback.
 *
 * @see \Kalimulhaq\Rememberry\Rememberry
 */
class Rememberry extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return 'rememberry';
    }
}
