<?php

namespace Kalimulhaq\Rememberry\Support;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Events\QueryExecuted;
use Kalimulhaq\Rememberry\Rememberry;
use RuntimeException;
use Throwable;

/**
 * Listens to every executed SQL statement and starts new cache entries for the tables a write
 * changed, so a cached model query never outlives a change made through Laravel.
 *
 * - A write is any statement `WriteStatement` reads tables from. This covers model saves,
 *   `DB::table()` writes, raw statements, `upsert`, `insertUsing`, `truncate` and schema changes.
 * - Inside a transaction the new entries start after the commit, never on a rollback. Starting
 *   them earlier would let another request store rows from before the commit under the new
 *   version. Outside a transaction they start at once.
 * - The tables of one transaction are collected, so many writes to one table start new entries
 *   once.
 * - One version bump on the database cache store is itself an `insert`. The `$busy` flag keeps the
 *   listener from reacting to the statements of its own bump.
 * - A bump that fails (the cache store is down) is reported and never thrown, because the write has
 *   already happened. A stale entry can then live until its fresh time ends.
 * - It is bound as a scoped service, so what it collects does not live past one request or job.
 */
class WriteWatcher
{
    protected bool $busy = false;

    /**
     * @var array<string, true> Namespaces to start again after the open transaction commits.
     */
    protected array $pending = [];

    public function __construct(protected Rememberry $rememberry, protected Config $config) {}

    public function handle(QueryExecuted $event): void
    {
        if ($this->busy || ! $this->config->get('rememberry.queries.watch_writes', true) || ! $this->rememberry->enabled()) {
            return;
        }

        $connection = $event->connection;

        if ($connection->pretending()) {
            return;
        }

        $tables = WriteStatement::tables($event->sql);

        if ($tables === []) {
            return;
        }

        $prefix = strtolower($connection->getTablePrefix());
        $excluded = array_map(
            fn (mixed $table) => strtolower($prefix.QueryNamespaces::name((string) $table)),
            (array) $this->config->get('rememberry.queries.exclude', []),
        );

        $namespaces = [];

        foreach ($tables as $table) {
            if (! in_array($table, $excluded, true)) {
                $namespaces[] = QueryNamespaces::table((string) $event->connectionName, (string) $connection->getDatabaseName(), $table);
            }
        }

        if ($namespaces === []) {
            return;
        }

        if ($connection->transactionLevel() === 0) {
            $this->bump($namespaces);

            return;
        }

        foreach ($namespaces as $namespace) {
            $this->pending[$namespace] = true;
        }

        // Every write adds its own callback. A rolled back write drops its callback but not its
        // table, and the next flush that does run picks it up. That can bump a table once more than
        // needed, never less.
        try {
            $connection->afterCommit(fn () => $this->flush());
        } catch (RuntimeException) {
            // No transaction manager on this connection, so the commit cannot be seen.
            $this->flush();
        }
    }

    protected function flush(): void
    {
        $namespaces = array_keys($this->pending);
        $this->pending = [];

        $this->bump($namespaces);
    }

    /**
     * @param  list<string>  $namespaces
     */
    protected function bump(array $namespaces): void
    {
        $this->busy = true;

        try {
            foreach ($namespaces as $namespace) {
                try {
                    $this->rememberry->bump($namespace);
                } catch (Throwable $e) {
                    // The write already happened. Failing it now would hide that, so the error is
                    // reported and the next namespaces still get their bump. An entry stored before
                    // the failure can be served until its fresh time ends.
                    report($e);
                }
            }
        } finally {
            $this->busy = false;
        }
    }
}
