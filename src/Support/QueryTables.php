<?php

namespace Kalimulhaq\Rememberry\Support;

use Illuminate\Contracts\Database\Query\Expression as ExpressionContract;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\Grammar;
use Illuminate\Database\Query\JoinClause;

/**
 * Lists every table a query builder reads, so a cached result can be tied to all of them.
 *
 * - It reads the `from` table, the joins, nested, `exists` and sub-select conditions, and unions.
 * - A sub-select that was written as an Expression (`selectSub`, `fromSub`, `joinSub`,
 *   `whereIn` with a query, `orderBy` with a query) is looked up in the sub-queries the builder
 *   recorded when it made them. The caller passes that record.
 * - When a table cannot be known, it gives `null` and the query is not cached. That is the case
 *   for a raw fragment that holds a `select` the builder did not make, for a table written as a
 *   raw expression, and for a sub-select of a builder that does not record its sub-queries.
 *   Being unable to see a table is never treated as "no table".
 */
class QueryTables
{
    /**
     * @param  array<string, list<string>|null>  $subs  The sub-queries the builder made: their SQL and tables.
     * @return list<string>|null The table names without prefix, schema and quotes, in lower case. Null when unknown.
     */
    public static function of(Builder $query, array $subs = []): ?array
    {
        $tables = [];

        if (! self::collect($query, $subs, $tables)) {
            return null;
        }

        return array_values(array_unique($tables));
    }

    /**
     * @param  array<string, list<string>|null>  $subs
     * @param  list<string>  $tables
     */
    protected static function collect(Builder $query, array $subs, array &$tables): bool
    {
        $grammar = $query->getGrammar();
        $source = $query instanceof JoinClause ? $query->table : $query->from;

        if (! self::source($source, $subs, $grammar, $tables)) {
            return false;
        }

        foreach (['columns', 'aggregate', 'joins', 'wheres', 'groups', 'havings', 'orders', 'unions', 'unionOrders'] as $property) {
            if (! self::walk($query->{$property} ?? null, $subs, $grammar, $tables)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The table a builder reads from: a name, or the wrapper around a recorded sub-select.
     *
     * @param  array<string, list<string>|null>  $subs
     * @param  list<string>  $tables
     */
    protected static function source(mixed $source, array $subs, Grammar $grammar, array &$tables): bool
    {
        if ($source === null) {
            return true;
        }

        if (is_string($source)) {
            // `users as u` reads `users`.
            $tables[] = QueryNamespaces::name((string) preg_split('/\s+as\s+/i', $source)[0]);

            return true;
        }

        if (! $source instanceof ExpressionContract) {
            return false;
        }

        $sql = (string) $source->getValue($grammar);
        $before = $sql;

        if (! self::expression($sql, $subs, $tables)) {
            return false;
        }

        // What is left of a made sub-select is its alias: `() as "alias"`. Anything else is a raw
        // table, which cannot be tied to a name.
        return $sql !== $before && preg_match('/^\(\)\s+as\s+\S+$/i', trim($sql)) === 1;
    }

    /**
     * Takes the recorded sub-selects out of the text and adds their tables. What is left must not
     * hold a `select`, because that would read tables nobody recorded.
     *
     * @param  array<string, list<string>|null>  $subs
     * @param  list<string>  $tables
     */
    protected static function expression(string &$sql, array $subs, array &$tables): bool
    {
        uksort($subs, fn (string $a, string $b) => strlen($b) <=> strlen($a));

        foreach ($subs as $subSql => $subTables) {
            if ($subSql !== '' && str_contains($sql, $subSql)) {
                if ($subTables === null) {
                    return false;
                }

                array_push($tables, ...$subTables);
                $sql = str_replace($subSql, '', $sql);
            }
        }

        return preg_match('/\bselect\b/i', $sql) !== 1;
    }

    /**
     * @param  array<string, list<string>|null>  $subs
     * @param  list<string>  $tables
     */
    protected static function walk(mixed $value, array $subs, Grammar $grammar, array &$tables): bool
    {
        if ($value instanceof EloquentBuilder || $value instanceof Relation) {
            $value = $value->toBase();
        }

        if ($value instanceof Builder) {
            // A builder keeps its own record of the sub-selects it made. A join is made by its
            // parent, so the parent's record stays valid for it.
            $own = method_exists($value, 'knownSubQueries') ? $value->knownSubQueries() : [];

            return self::collect($value, [...$subs, ...$own], $tables);
        }

        if ($value instanceof ExpressionContract) {
            $sql = (string) $value->getValue($grammar);

            return self::expression($sql, $subs, $tables);
        }

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if ($key === 'sql' && is_string($item)) {
                    if (! self::expression($item, $subs, $tables)) {
                        return false;
                    }

                    continue;
                }

                if (! self::walk($item, $subs, $grammar, $tables)) {
                    return false;
                }
            }
        }

        return true;
    }
}
