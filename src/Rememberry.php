<?php

namespace Kalimulhaq\Rememberry;

use Closure;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Connection;
use Kalimulhaq\Rememberry\Contracts\KeyScope;
use Kalimulhaq\Rememberry\Support\KeyBuilder;
use Kalimulhaq\Rememberry\Support\QueryNamespaces;
use Kalimulhaq\Rememberry\Support\VersionStore;

/**
 * Remembers the result of an expensive call, so any method, query or endpoint can use it.
 *
 * - A value is fresh for a set time. After that the old value is still served for a stale
 *   window while one refresh runs after the response (`Cache::flexible`), so a caller does not
 *   wait on a slow call once a value exists.
 * - When there is no value yet, one caller computes it and the others wait for it. A waiter
 *   that waits too long computes the value itself instead of failing.
 * - The key holds the namespace, a version, the scope (by default the user) and a hash of the
 *   normalized inputs, so a result is never served to a caller whose inputs or scope differ.
 *   Pass `shared: true` only when the result cannot depend on who is asking.
 * - Invalidation is the two windows, plus `bump()` for an explicit reset of one namespace.
 *   No cache tags are used, so it works on every cache store.
 * - Windows, lock times and the off switch are in `config/config.php`.
 *
 * A callback that returns null runs on every call, unless null caching is on (config
 * `cache_null` or the `cacheNull` argument). Return plain arrays and scalars, not objects
 * such as Eloquent models, from a callback that is cached across deploys.
 */
class Rememberry
{
    public function __construct(
        protected CacheFactory $cache,
        protected Config $config,
        protected Container $container,
    ) {}

    /**
     * Whether the cache is on. When it is off, `remember()` only runs the callback.
     */
    public function enabled(): bool
    {
        return (bool) $this->config->get('rememberry.enabled', true);
    }

    /**
     * @param  string  $namespace  Dotted name of the call site, for example `stats.customers`.
     * @param  array<int|string, mixed>  $parts  Every input that changes the result.
     * @param  Closure  $callback  Computes the result when it is not cached.
     * @param  bool  $shared  True only when the result is the same for every caller.
     * @param  int|null  $fresh  Seconds the value is served as is. Null uses the namespace or default window.
     * @param  int|null  $stale  Seconds the old value is served while it refreshes. Null uses the namespace or default window.
     * @param  bool|null  $cacheNull  True to remember a null result. Null uses the `cache_null` config.
     */
    public function remember(
        string $namespace,
        array $parts,
        Closure $callback,
        bool $shared = false,
        ?int $fresh = null,
        ?int $stale = null,
        ?bool $cacheNull = null,
    ): mixed {
        if (! $this->enabled()) {
            return $callback();
        }

        $cacheNull ??= (bool) $this->config->get('rememberry.cache_null', false);

        $cache = $this->repository();
        $key = $this->keys($cache)->make($namespace, $parts, $shared, $cacheNull);

        $fresh = max(0, $fresh ?? $this->window($namespace, 'fresh'));
        $stale = max(0, $stale ?? $this->window($namespace, 'stale'));
        $windows = [$fresh, $fresh + $stale];

        if ($cacheNull) {
            // The wrapper is never null, so the store keeps it. Unwrap after the read.
            $wrapped = $this->read($cache, $key, $windows, fn () => ['value' => $callback()]);

            return $wrapped['value'];
        }

        return $this->read($cache, $key, $windows, $callback);
    }

    /**
     * Start new entries for one namespace. The old entries are left to expire.
     */
    public function bump(string $namespace): void
    {
        $this->versions($this->repository())->bump($namespace);
    }

    /**
     * The current version token of a namespace. It changes every time the namespace is bumped, so a
     * key that holds it stops matching.
     */
    public function version(string $namespace): string
    {
        return $this->versions($this->repository())->get($namespace);
    }

    /**
     * Start new entries for the cached queries that read one table, for a change the package
     * cannot see: a write made by another application, a trigger, or a cascading delete.
     *
     * @param  string  $table  The table name as written in a query, without the table prefix.
     * @param  string|null  $connection  The connection name. Null uses the default connection.
     */
    public function bumpTable(string $table, ?string $connection = null): void
    {
        /** @var Connection $database */
        $database = $this->container->make('db')->connection($connection);

        $this->bump(QueryNamespaces::table(
            (string) $database->getName(),
            (string) $database->getDatabaseName(),
            $database->getTablePrefix().$table,
        ));
    }

    /**
     * A warm key goes straight to `Cache::flexible`. A cold key is read under a lock that wraps
     * the whole read and store, so a waiter finds the stored value instead of computing again.
     *
     * @param  array{0: int, 1: int}  $windows
     */
    protected function read(CacheRepository $cache, string $key, array $windows, Closure $callback): mixed
    {
        $store = $cache->getStore();

        if (! $store instanceof LockProvider || $cache->has($key)) {
            return $cache->flexible($key, $windows, $callback);
        }

        $lock = $store->lock(
            $this->prefix().':lock:'.$key,
            (int) $this->config->get('rememberry.lock.hold', 60),
        );

        // Only the wait for the lock is caught. A LockTimeoutException thrown by the callback itself
        // (for example from its own lock) is the caller's error and must come out as it is.
        try {
            $lock->block((int) $this->config->get('rememberry.lock.wait', 15));
        } catch (LockTimeoutException) {
            return $cache->flexible($key, $windows, $callback);
        }

        try {
            return $cache->flexible($key, $windows, $callback);
        } finally {
            $lock->release();
        }
    }

    protected function window(string $namespace, string $name): int
    {
        /** @var array<string, array<string, mixed>> $namespaces */
        $namespaces = $this->config->get('rememberry.namespaces', []);

        return (int) ($namespaces[$namespace][$name] ?? $this->config->get("rememberry.{$name}", 60));
    }

    protected function repository(): CacheRepository
    {
        /** @var CacheRepository */
        return $this->cache->store($this->config->get('rememberry.store'));
    }

    protected function versions(CacheRepository $cache): VersionStore
    {
        return new VersionStore($cache, $this->prefix());
    }

    protected function keys(CacheRepository $cache): KeyBuilder
    {
        return new KeyBuilder($this->versions($cache), $this->container->make(KeyScope::class), $this->prefix());
    }

    protected function prefix(): string
    {
        return (string) $this->config->get('rememberry.prefix', 'rememberry');
    }
}
