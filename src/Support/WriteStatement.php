<?php

namespace Kalimulhaq\Rememberry\Support;

/**
 * Finds the tables a SQL statement writes to, so the model query cache can drop the results
 * that read them.
 *
 * - It reads `insert`, `replace`, `update`, `delete`, `truncate`, `merge`, `alter`, `drop`,
 *   `create` and `rename` statements, also when a `with` list leads them. Every other
 *   statement, a `select` included, gives no tables.
 * - It understands the quoting of MySQL, PostgreSQL, SQLite and SQL Server, and names with a
 *   schema or database in front. A name is returned without them, in lower case.
 * - An `update` or `delete` also gives the tables in its top-level `from` and `join` lists.
 *   That can drop more results than needed, never fewer. A sub-query inside a condition is
 *   only read, so it is left out.
 * - It is a reader of common statements, not a SQL parser. A write the database does behind
 *   the scenes (a trigger, a cascade, a stored procedure) is not visible here.
 */
class WriteStatement
{
    /**
     * @return list<string> The written table names. Empty when the statement writes nothing.
     */
    public static function tables(string $sql): array
    {
        // Most statements are selects. This check keeps them away from the tokenizer. It looks at the
        // whole text, because a string can hold several statements: `begin; update a set ...`.
        if (! preg_match('/\b(?:insert|replace|update|delete|truncate|merge|alter|drop|create|rename)\b/i', $sql)) {
            return [];
        }

        $tables = [];

        foreach (self::statements(self::tokenize($sql)) as $tokens) {
            $start = self::statementStart($tokens);

            if ($start === null) {
                continue;
            }

            $verb = $tokens[$start]['text'];

            array_push($tables, ...match ($verb) {
                'insert', 'replace', 'merge' => self::target($tokens, $start + 1),
                'update' => self::update($tokens, $start + 1),
                'delete' => self::delete($tokens, $start + 1),
                'truncate', 'alter', 'drop', 'create', 'rename' => self::ddl($tokens, $start),
                default => [],
            });
        }

        return array_values(array_unique(array_filter($tables, fn (string $table) => $table !== '')));
    }

    /**
     * Cuts the tokens at every `;`, so each statement of a multi-statement text is read on its own.
     *
     * @param  list<array{kind: string, text: string, depth: int}>  $tokens
     * @return list<list<array{kind: string, text: string, depth: int}>>
     */
    protected static function statements(array $tokens): array
    {
        $statements = [];
        $current = [];

        foreach ($tokens as $token) {
            if ($token['kind'] === 'punct' && $token['text'] === ';') {
                $statements[] = $current;
                $current = [];

                continue;
            }

            $current[] = $token;
        }

        $statements[] = $current;

        return array_values(array_filter($statements, fn (array $statement) => $statement !== []));
    }

    /**
     * Splits the statement into words, names, punctuation and a depth for each token.
     * Comments are dropped and a string literal becomes one token.
     *
     * @return list<array{kind: string, text: string, depth: int}>
     */
    protected static function tokenize(string $sql): array
    {
        $tokens = [];
        $depth = 0;
        $length = strlen($sql);
        $i = 0;

        while ($i < $length) {
            $char = $sql[$i];

            if (ctype_space($char)) {
                $i++;
            } elseif ($char === '/' && ($sql[$i + 1] ?? '') === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $length : $end + 2;
            } elseif ($char === '-' && ($sql[$i + 1] ?? '') === '-') {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $length : $end + 1;
            } elseif ($char === "'") {
                $i = self::skipQuoted($sql, $i, "'");
                $tokens[] = ['kind' => 'literal', 'text' => '', 'depth' => $depth];
            } elseif ($char === '"' || $char === '`') {
                $end = self::skipQuoted($sql, $i, $char);
                $tokens[] = ['kind' => 'name', 'text' => strtolower(substr($sql, $i + 1, $end - $i - 2)), 'depth' => $depth];
                $i = $end;
            } elseif ($char === '[') {
                $end = strpos($sql, ']', $i);
                $end = $end === false ? $length : $end;
                $tokens[] = ['kind' => 'name', 'text' => strtolower(substr($sql, $i + 1, $end - $i - 1)), 'depth' => $depth];
                $i = $end + 1;
            } elseif (preg_match('/\G[A-Za-z0-9_$@#]+/', $sql, $match, 0, $i)) {
                $tokens[] = ['kind' => 'word', 'text' => strtolower($match[0]), 'depth' => $depth];
                $i += strlen($match[0]);
            } else {
                if ($char === '(') {
                    $depth++;
                }

                if ($char === ')') {
                    $depth = max(0, $depth - 1);
                }

                $tokens[] = ['kind' => 'punct', 'text' => $char, 'depth' => $char === ')' ? $depth : ($char === '(' ? $depth - 1 : $depth)];
                $i++;
            }
        }

        return $tokens;
    }

    /**
     * The index just after a quoted text, where a doubled quote is a quote inside the text.
     */
    protected static function skipQuoted(string $sql, int $start, string $quote): int
    {
        $length = strlen($sql);
        $i = $start + 1;

        while ($i < $length) {
            if ($sql[$i] === $quote) {
                if (($sql[$i + 1] ?? '') === $quote) {
                    $i += 2;

                    continue;
                }

                return $i + 1;
            }

            // A backslash escape is MySQL's way to put a quote inside a string.
            $i += ($sql[$i] === '\\' && $quote === "'") ? 2 : 1;
        }

        return $length;
    }

    /**
     * Index of the verb of the statement. After a `with` list it is the first top-level verb,
     * because the list bodies sit inside parentheses.
     *
     * @param  list<array{kind: string, text: string, depth: int}>  $tokens
     */
    protected static function statementStart(array $tokens): ?int
    {
        $first = $tokens[0] ?? null;

        if ($first === null || $first['kind'] !== 'word') {
            return null;
        }

        if ($first['text'] !== 'with') {
            return 0;
        }

        foreach ($tokens as $index => $token) {
            if ($index > 0 && $token['kind'] === 'word' && $token['depth'] === 0
                && in_array($token['text'], ['insert', 'update', 'delete', 'merge', 'select'], true)) {
                return $token['text'] === 'select' ? null : $index;
            }
        }

        return null;
    }

    /**
     * The one table an `insert`, `replace` or `merge` writes: the name after the verb, skipping
     * the words that can sit between (`into`, `ignore`, `or replace`, `low_priority`).
     *
     * @param  list<array{kind: string, text: string, depth: int}>  $tokens
     * @return list<string>
     */
    protected static function target(array $tokens, int $from): array
    {
        $skip = ['into', 'ignore', 'low_priority', 'high_priority', 'delayed', 'or', 'replace', 'abort', 'fail', 'rollback', 'only', 'table'];
        $seenInto = false;

        for ($i = $from; $i < count($tokens); $i++) {
            $token = $tokens[$i];

            // SQL Server: `insert top (5) into t`. A table can be named `top`, so only before `into`.
            if (! $seenInto && $token['kind'] === 'word' && $token['text'] === 'top') {
                $i = self::afterTop($tokens, $i) - 1;

                continue;
            }

            if ($token['kind'] === 'word' && $token['text'] === 'into') {
                $seenInto = true;
            }

            if ($token['depth'] !== 0 || $token['kind'] === 'punct') {
                return [];
            }

            if ($token['kind'] === 'word' && in_array($token['text'], $skip, true)) {
                continue;
            }

            return [self::name($tokens, $i)];
        }

        return [];
    }

    /**
     * @param  list<array{kind: string, text: string, depth: int}>  $tokens
     * @return list<string>
     */
    protected static function update(array $tokens, int $from): array
    {
        $tables = [];
        $count = count($tokens);
        $skip = ['only', 'ignore', 'low_priority', 'or', 'replace', 'abort', 'fail', 'rollback'];

        while (true) {
            $token = self::at($tokens, $from);

            if ($token['kind'] === 'word' && $token['text'] === 'top' && self::isPunct($tokens, $from + 1, '(')) {
                $from = self::afterTop($tokens, $from);
            } elseif ($token['kind'] === 'word' && in_array($token['text'], $skip, true)) {
                $from++;
            } else {
                break;
            }
        }

        // The list between `update` and `set`: `a`, `a join b on ...`, `a, b`.
        for ($i = $from; $i < $count; $i++) {
            $token = $tokens[$i];

            if ($token['depth'] === 0 && $token['kind'] === 'word' && $token['text'] === 'set') {
                break;
            }

            if ($token['depth'] !== 0) {
                continue;
            }

            if ($i === $from || self::follows($tokens, $i, ['join', ','])) {
                $tables[] = self::name($tokens, $i);
            }
        }

        return [...$tables, ...self::fromTables($tokens, $i)];
    }

    /**
     * @param  list<array{kind: string, text: string, depth: int}>  $tokens
     * @return list<string>
     */
    protected static function delete(array $tokens, int $from): array
    {
        return self::fromTables($tokens, $from);
    }

    /**
     * The names after a top-level `from`, `join` or `using`, and after a comma that continues
     * such a list.
     *
     * @param  list<array{kind: string, text: string, depth: int}>  $tokens
     * @return list<string>
     */
    protected static function fromTables(array $tokens, int $from): array
    {
        $tables = [];
        $count = count($tokens);
        $inList = false;

        for ($i = $from; $i < $count; $i++) {
            $token = $tokens[$i];

            if ($token['depth'] !== 0) {
                continue;
            }

            if ($token['kind'] === 'word' && in_array($token['text'], ['from', 'join', 'using'], true)) {
                $inList = true;
                $next = self::at($tokens, $i + 1);

                // PostgreSQL: `delete from only t`.
                if ($next['kind'] === 'word' && $next['text'] === 'only') {
                    $next = self::at($tokens, $i + 2);
                    $i++;
                }

                if ($next['kind'] !== 'punct' && $next['kind'] !== 'end' && $next['depth'] === 0) {
                    $tables[] = self::name($tokens, $i + 1);
                }

                continue;
            }

            if ($token['kind'] === 'word' && in_array($token['text'], ['where', 'order', 'limit', 'returning', 'on', 'set', 'group', 'having'], true)) {
                $inList = false;
            }

            if ($inList && $token['kind'] === 'punct' && $token['text'] === ',') {
                $at = $i + 1;

                if (self::at($tokens, $at)['text'] === 'only') {
                    $at++;
                }

                $next = self::at($tokens, $at);

                if ($next['kind'] !== 'punct' && $next['kind'] !== 'end' && $next['depth'] === 0) {
                    $tables[] = self::name($tokens, $at);
                }
            }
        }

        return $tables;
    }

    /**
     * `truncate table a`, `alter table a`, `drop table a, b`, `create table a`, `rename table a to b`.
     * A statement on anything but a table, an index or a view for example, gives no tables.
     *
     * @param  list<array{kind: string, text: string, depth: int}>  $tokens
     * @return list<string>
     */
    protected static function ddl(array $tokens, int $verbIndex): array
    {
        $verb = $tokens[$verbIndex]['text'];
        $count = count($tokens);
        $i = $verbIndex + 1;

        // `create temporary table`, `create global temporary table`, `create unlogged table`.
        while ($i < $count && $tokens[$i]['kind'] === 'word' && in_array($tokens[$i]['text'], ['temporary', 'temp', 'global', 'local', 'unlogged', 'virtual'], true)) {
            $i++;
        }

        // `truncate a` has no `table` word.
        $hasTable = self::at($tokens, $i)['kind'] === 'word' && self::at($tokens, $i)['text'] === 'table';

        if ($hasTable) {
            $i++;
        } elseif ($verb !== 'truncate') {
            return [];
        }

        $tables = [];

        while ($i < $count) {
            $token = $tokens[$i];

            if ($token['depth'] !== 0 || $token['kind'] === 'punct') {
                break;
            }

            if ($token['kind'] === 'word' && in_array($token['text'], ['if', 'not', 'exists', 'only'], true)) {
                $i++;

                continue;
            }

            $tables[] = self::name($tokens, $i);
            $i = self::afterName($tokens, $i);

            // `rename table a to b, c to d`: both sides change. `alter table a rename to b` too.
            if ($verb === 'rename' && self::at($tokens, $i)['text'] === 'to') {
                $tables[] = self::name($tokens, $i + 1);
                $i = self::afterName($tokens, $i + 1);
            }

            if (self::at($tokens, $i)['text'] === ',' && $verb !== 'create' && $verb !== 'alter') {
                $i++;

                continue;
            }

            break;
        }

        if ($verb === 'alter') {
            for ($j = $i; $j < $count - 1; $j++) {
                if ($tokens[$j]['depth'] === 0 && $tokens[$j]['text'] === 'rename' && $tokens[$j]['kind'] === 'word') {
                    $k = $j + 1;

                    if (self::at($tokens, $k)['text'] === 'to' || self::at($tokens, $k)['text'] === 'as') {
                        $tables[] = self::name($tokens, $k + 1);
                    }
                }
            }
        }

        return $tables;
    }

    /**
     * The last part of the (possibly qualified) name that starts at the index.
     *
     * @param  list<array{kind: string, text: string, depth: int}>  $tokens
     */
    protected static function name(array $tokens, int $index): string
    {
        $end = self::afterName($tokens, $index);
        $last = $tokens[$end - 1] ?? null;

        return $last !== null && $last['kind'] !== 'punct' ? $last['text'] : '';
    }

    /**
     * The index after the name that starts at the index: `a`, `a.b`, `a.b.c`, `a..b`.
     *
     * @param  list<array{kind: string, text: string, depth: int}>  $tokens
     */
    protected static function afterName(array $tokens, int $index): int
    {
        $i = $index + 1;

        while (self::isPunct($tokens, $i, '.')) {
            $i++;

            // `db..table` on SQL Server has an empty schema.
            if (self::isPunct($tokens, $i, '.')) {
                $i++;
            }

            if (isset($tokens[$i]) && $tokens[$i]['kind'] !== 'punct') {
                $i++;
            }
        }

        return $i;
    }

    /**
     * The index after a SQL Server `top (n)`, `top n` and a following `percent`.
     *
     * @param  list<array{kind: string, text: string, depth: int}>  $tokens
     */
    protected static function afterTop(array $tokens, int $index): int
    {
        $i = $index + 1;

        if (self::isPunct($tokens, $i, '(')) {
            while ($i < count($tokens) && ! (self::isPunct($tokens, $i, ')') && $tokens[$i]['depth'] === $tokens[$index]['depth'])) {
                $i++;
            }

            $i++;
        } else {
            $i++;
        }

        if (self::at($tokens, $i)['text'] === 'percent') {
            $i++;
        }

        return $i;
    }

    /**
     * The token at the index, or an empty end token past the last one.
     *
     * @param  list<array{kind: string, text: string, depth: int}>  $tokens
     * @return array{kind: string, text: string, depth: int}
     */
    protected static function at(array $tokens, int $index): array
    {
        return $tokens[$index] ?? ['kind' => 'end', 'text' => '', 'depth' => 0];
    }

    /**
     * @param  list<array{kind: string, text: string, depth: int}>  $tokens
     */
    protected static function isPunct(array $tokens, int $index, string $text): bool
    {
        $token = self::at($tokens, $index);

        return $token['kind'] === 'punct' && $token['text'] === $text;
    }

    /**
     * Whether the token before the index is one of the given words or punctuation marks.
     *
     * @param  list<array{kind: string, text: string, depth: int}>  $tokens
     * @param  list<string>  $texts
     */
    protected static function follows(array $tokens, int $index, array $texts): bool
    {
        $before = $tokens[$index - 1] ?? null;

        return $before !== null && $before['depth'] === 0 && in_array($before['text'], $texts, true);
    }
}
