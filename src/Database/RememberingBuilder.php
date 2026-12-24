<?php

namespace Kalimulhaq\Rememberry\Database;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
use Kalimulhaq\Rememberry\Rememberry;
use Kalimulhaq\Rememberry\Support\QueryNamespaces;
use Kalimulhaq\Rememberry\Support\QueryTables;
use stdClass;

/**
 * A query builder that can remember the rows of a read, so the same query does not reach the
 * database again until a table it reads is written.
 *
 * - `runSelect()` runs every `get`, `first`, `find`, `count`, `sum`, `pluck` and `paginate`, and
 *   `exists()` runs the `exists` check. Both ask the cache first. `cursor()` streams rows and is
 *   never cached. `chunk()`, `each()` and `lazy()` read their pages through `get()`, so each page
 *   is cached on its own.
 * - The key holds the connection, the database, the SQL, the bindings and the version of every
 *   table the query reads. A write to any of those tables starts a new version (see
 *   `WriteWatcher`), so the old entry is never read again.
 * - The key is made before the query runs, and a miss reads from the primary. A write that lands
 *   while the query runs, or a replica that lags, can then only store rows under a version that
 *   is already behind.
 * - A query runs live and stores nothing when its result could be wrong or cannot be stored:
 *   inside an open transaction, with a lock, on the write connection, in pretend mode, when a
 *   table cannot be known, when a binding or value is not plain text or a number, when the
 *   tables are excluded in config, when it orders by a random value, or when the result is larger
 *   than `max_rows`. A result that is too large or holds a binary value leaves a small marker in
 *   the cache, so the next calls run the query without queueing on the lock.
 * - `cached()` turns the cache on for this query and `withoutCache()` turns it off. The traits in
 *   `Kalimulhaq\Rememberry\Concerns` choose the default for a model.
 */
class RememberingBuilder extends Builder
{
    protected bool $remembering = false;

    protected ?int $rememberFor = null;

    protected bool $rememberShared = true;

    /**
     * The SQL and the tables of every sub-select this builder made, so a sub-select that became
     * part of a larger SQL text can still be tied to its tables.
     *
     * @var array<string, list<string>|null>
     */
    protected array $subTables = [];

    /**
     * Remember the result of this query.
     *
     * @param  int|null  $fresh  Seconds the result is served. Null uses the `queries.fresh` config.
     * @param  bool  $shared  True when every user may be served the same result. False keeps one entry per user.
     */
    public function cached(?int $fresh = null, bool $shared = true): static
    {
        $this->remembering = true;
        $this->rememberFor = $fresh;
        $this->rememberShared = $shared;

        return $this;
    }

    /**
     * Run this query on the database, without the cache.
     */
    public function withoutCache(): static
    {
        $this->remembering = false;

        return $this;
    }

    /**
     * @return array<string, list<string>|null>
     */
    public function knownSubQueries(): array
    {
        return $this->subTables;
    }

    /**
     * Records the tables of a sub-select at the moment the builder turns it into SQL.
     *
     * This runs for every sub-select, also when the query never asks for the cache, because
     * `->withCount('x')->cached()` may call `cached()` after the sub-select was made.
     *
     * @param  mixed  $query
     * @return array{0: string, 1: array<int, mixed>}
     */
    protected function parseSub($query)
    {
        /** @var array{0: string, 1: array<int, mixed>} $parsed */
        $parsed = parent::parseSub($query);

        $base = $query instanceof EloquentBuilder || $query instanceof Relation ? $query->toBase() : $query;

        $this->subTables[$parsed[0]] = $base instanceof Builder
            ? QueryTables::of($base, $base instanceof self ? $base->knownSubQueries() : [])
            : null;

        return $parsed;
    }

    /**
     * @return array<int, mixed>
     */
    protected function runSelect()
    {
        // The engine is made once per query, and only for a query that asks for the cache.
        $engine = $this->remembering ? $this->engine() : null;

        if ($engine === null || ! $this->rememberable($engine)) {
            return parent::runSelect();
        }

        $this->applyBeforeQueryCallbacks();

        return $this->lookup(
            $engine,
            'select',
            $this->toSql(),
            fn () => parent::runSelect(),
            fn (array $rows) => $this->pack($rows),
            fn (array $payload) => $this->unpack($payload),
        );
    }

    /**
     * @return bool
     */
    public function exists()
    {
        $engine = $this->remembering ? $this->engine() : null;

        if ($engine === null || ! $this->rememberable($engine)) {
            return parent::exists();
        }

        $this->applyBeforeQueryCallbacks();

        return (bool) $this->lookup(
            $engine,
            'exists',
            $this->grammar->compileExists($this),
            fn () => parent::exists(),
            fn (bool $exists) => ['exists' => $exists],
            fn (array $payload) => array_key_exists('exists', $payload) ? (bool) $payload['exists'] : null,
        );
    }

    /**
     * The checks that need no SQL: the switches and the state of the connection.
     */
    protected function rememberable(Rememberry $engine): bool
    {
        $database = $this->database();

        return $this->remembering
            && ! $this->useWritePdo
            && ! $this->lock
            && $database !== null
            && $database->transactionLevel() === 0
            && ! $database->pretending()
            && ! $this->ordersAtRandom()
            && $engine->enabled();
    }

    /**
     * Whether the query orders by a random value. A cached result would keep the same order, which
     * is not what the caller asked for.
     */
    protected function ordersAtRandom(): bool
    {
        foreach ([...($this->orders ?? []), ...($this->unionOrders ?? [])] as $order) {
            if (isset($order['sql']) && is_string($order['sql']) && preg_match('/\b(?:rand|random|newid)\s*\(/i', $order['sql']) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reads the result from the cache, or runs the query on the primary and stores it.
     *
     * @param  Closure(): mixed  $run  Runs the query.
     * @param  Closure(mixed): (array<string, mixed>|null)  $pack  The stored form of a result. Null when it must not be stored.
     * @param  Closure(array<string, mixed>): mixed  $unpack  Builds the result from the stored form. Null when the stored form is not one this class made.
     */
    protected function lookup(Rememberry $engine, string $kind, string $sql, Closure $run, Closure $pack, Closure $unpack): mixed
    {
        $database = $this->database();
        $parts = $database === null ? null : $this->keyParts($engine, $kind, $sql, $database);

        if ($parts === null) {
            return $run();
        }

        $live = null;

        /** @var array<string, mixed>|null $payload */
        $payload = $engine->remember(
            QueryNamespaces::ROOT,
            $parts,
            function () use ($run, $pack, &$live) {
                $result = $this->onPrimary($run);
                $packed = $pack($result);

                if ($packed === null) {
                    $live = [$result];

                    // A small marker is stored instead of the result. Without it every call would find a
                    // cold key and queue on the lock just to run the query again.
                    return ['live' => true];
                }

                return $packed;
            },
            $this->rememberShared,
            $this->fresh(),
            0,
            false,
        );

        if ($live !== null) {
            return $live[0];
        }

        // The marker of an earlier call, or a stored form this class did not make: run the query.
        $result = is_array($payload) && ! isset($payload['live']) ? $unpack($payload) : null;

        return $result ?? $run();
    }

    /**
     * Seconds a result is served: the query's own time, then the `queries` namespace entry of the
     * `namespaces` config, then `queries.fresh`.
     */
    protected function fresh(): int
    {
        $config = $this->config();

        return (int) ($this->rememberFor
            ?? $config->get('rememberry.namespaces.'.QueryNamespaces::ROOT.'.fresh')
            ?? $config->get('rememberry.queries.fresh', 60));
    }

    /**
     * Everything that decides the result, or null when the query must run live.
     *
     * @return array<string, mixed>|null
     */
    protected function keyParts(Rememberry $engine, string $kind, string $sql, Connection $database): ?array
    {
        $tables = QueryTables::of($this, $this->subTables);

        if ($tables === null || $tables === []) {
            return null;
        }

        $prefix = strtolower($database->getTablePrefix());
        $excluded = array_map(
            fn (mixed $table) => strtolower(QueryNamespaces::name((string) $table)),
            (array) $this->config()->get('rememberry.queries.exclude', []),
        );

        $bindings = $this->getBindings();
        // `fetchUsing` exists from Laravel 13 only.
        $fetch = get_object_vars($this)['fetchUsing'] ?? null;

        if (! $this->plain($bindings) || ! $this->plain($fetch) || ! $this->plain($sql)) {
            return null;
        }

        $connection = (string) $database->getName();
        $databaseName = (string) $database->getDatabaseName();
        $versions = [];

        foreach ($tables as $table) {
            if (in_array($table, $excluded, true)) {
                return null;
            }

            $namespace = QueryNamespaces::table($connection, $databaseName, $prefix.$table);
            $versions[$namespace] = $engine->version($namespace);
        }

        return [
            'kind' => $kind,
            'connection' => $connection,
            'database' => $databaseName,
            'identity' => $this->identity($database),
            'sql' => $sql,
            'bindings' => $bindings,
            'fetch' => $fetch,
            'versions' => $versions,
        ];
    }

    /**
     * A hash of what tells two connections of the same name and database apart: the server, the
     * schema or search path, and the primary of a read/write split. Two tenants that share a connection
     * name and a database name but not a schema or a host must never share an entry. The password is
     * not part of it.
     */
    protected function identity(Connection $database): string
    {
        $config = $database->getConfig() ?? [];
        $keys = ['driver', 'host', 'port', 'database', 'schema', 'search_path', 'unix_socket'];
        $write = is_array($config['write'] ?? null) ? $config['write'] : [];

        return hash('sha256', serialize([
            array_intersect_key($config, array_flip($keys)),
            array_intersect_key($write, array_flip($keys)),
        ]));
    }

    /**
     * Runs a read on the primary, even when the connection has a read/write split.
     *
     * @param  Closure(): mixed  $run
     */
    protected function onPrimary(Closure $run): mixed
    {
        $previous = $this->useWritePdo;
        $this->useWritePdo = true;

        try {
            return $run();
        } finally {
            $this->useWritePdo = $previous;
        }
    }

    /**
     * The stored form of the rows: plain arrays and a flag for objects. Null when the rows hold
     * a value the cache cannot keep as it is, or are more than `max_rows`.
     *
     * @param  array<int, mixed>  $rows
     * @return array{rows: list<array<string, mixed>>, objects: bool}|null
     */
    protected function pack(array $rows): ?array
    {
        $max = (int) $this->config()->get('rememberry.queries.max_rows', 1000);

        if ($max > 0 && count($rows) > $max) {
            return null;
        }

        $objects = isset($rows[0]) && $rows[0] instanceof stdClass;
        $packed = [];

        foreach ($rows as $row) {
            if ($objects !== ($row instanceof stdClass) || (! $objects && ! is_array($row))) {
                return null;
            }

            $row = (array) $row;

            if (! $this->plain($row)) {
                return null;
            }

            $packed[] = $row;
        }

        return ['rows' => $packed, 'objects' => $objects];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<int, mixed>|null Null when the payload is not a stored result of this class.
     */
    protected function unpack(array $payload): ?array
    {
        $rows = $payload['rows'] ?? null;

        if (! is_array($rows)) {
            return null;
        }

        /** @var list<array<string, mixed>> $rows */
        return ($payload['objects'] ?? false) ? array_map(fn (array $row) => (object) $row, $rows) : $rows;
    }

    /**
     * Whether the value is made only of null, numbers, valid UTF-8 text, booleans and arrays of
     * those. A binary string, an object or a stream cannot be a key part or a stored row.
     */
    protected function plain(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (! $this->plain($item)) {
                    return false;
                }
            }

            return true;
        }

        if (is_string($value)) {
            return mb_check_encoding($value, 'UTF-8');
        }

        if (is_float($value)) {
            return is_finite($value);
        }

        return $value === null || is_scalar($value);
    }

    /**
     * The connection, when it is a full Laravel connection. A stand-in connection is never cached.
     */
    protected function database(): ?Connection
    {
        return $this->connection instanceof Connection ? $this->connection : null;
    }

    protected function engine(): Rememberry
    {
        return Container::getInstance()->make(Rememberry::class);
    }

    protected function config(): Config
    {
        return Container::getInstance()->make('config');
    }
}
