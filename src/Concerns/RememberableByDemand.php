<?php

namespace Kalimulhaq\Rememberry\Concerns;

use Illuminate\Database\Query\Builder;
use Kalimulhaq\Rememberry\Database\RememberingBuilder;

/**
 * Lets a model remember the result of a query when the query asks for it.
 *
 * Nothing is cached until `->cached()` is written:
 *
 *     Post::query()->where('published', true)->cached()->get();
 *     Post::query()->cached(300)->count();                 // fresh for 300 seconds
 *     Post::query()->cached(shared: false)->get();         // one entry per user
 *
 * A write to a table the query reads starts new entries for that table, so the next call reads the
 * database again. See `RememberingBuilder` for the queries that are never cached.
 *
 * Use this trait or `Rememberable` on a model, never both.
 */
trait RememberableByDemand
{
    /**
     * Create a new base query builder that can remember its results.
     */
    protected function newBaseQueryBuilder(): Builder
    {
        $connection = $this->getConnection();

        return new RememberingBuilder($connection, $connection->getQueryGrammar(), $connection->getPostProcessor());
    }
}
