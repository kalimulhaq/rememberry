<?php

namespace Kalimulhaq\Rememberry\Concerns;

use Illuminate\Database\Query\Builder;
use Kalimulhaq\Rememberry\Database\RememberingBuilder;

/**
 * Lets a model remember the result of every read query.
 *
 *     Post::query()->where('published', true)->get();                // cached
 *     Post::query()->where('published', true)->withoutCache()->get(); // read from the database
 *     Post::query()->cached(300)->count();                            // cached, fresh for 300 seconds
 *
 * A write to a table the query reads starts new entries for that table, so the next call reads the
 * database again. See `RememberingBuilder` for the queries that are never cached.
 *
 * Use this trait or `RememberableByDemand` on a model, never both.
 */
trait Rememberable
{
    use RememberableByDemand {
        newBaseQueryBuilder as private newDemandQueryBuilder;
    }

    /**
     * Create a new base query builder that remembers its results unless told not to.
     */
    protected function newBaseQueryBuilder(): Builder
    {
        /** @var RememberingBuilder $builder */
        $builder = $this->newDemandQueryBuilder();

        return $builder->cached();
    }
}
