<?php

namespace Kalimulhaq\Rememberry\Support;

/**
 * Names the namespaces the model query cache uses.
 *
 * - The root `queries` is the namespace of every stored result. Starting new entries for it
 *   drops every cached query at once.
 * - Each table has its own namespace, `queries.{connection}.{database}.{table}`. Its version
 *   token is part of the key of every query that touches the table, and a write to the table
 *   starts a new token.
 * - A segment keeps only letters, digits, `_` and `-`, so a file path or a table name with odd
 *   characters is still a safe cache key. Two names that clean to the same text share a
 *   namespace, which only invalidates more, never less.
 */
class QueryNamespaces
{
    public const ROOT = 'queries';

    /**
     * @param  string  $table  The table name as the database sees it, with its prefix.
     */
    public static function table(string $connection, string $database, string $table): string
    {
        return implode('.', [
            self::ROOT,
            self::segment($connection),
            self::segment($database),
            self::segment(self::name($table)),
        ]);
    }

    /**
     * The table name without its schema or quotes, in lower case, so the name a query is written
     * with and the name a write statement shows are the same.
     */
    public static function name(string $table): string
    {
        $parts = explode('.', $table);
        $last = (string) end($parts);

        return strtolower(trim($last, " \t\n\r`\"[]'"));
    }

    protected static function segment(string $value): string
    {
        return (string) preg_replace('/[^A-Za-z0-9_-]+/', '_', $value);
    }
}
