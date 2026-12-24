<?php

namespace Kalimulhaq\Rememberry\Tests\Unit\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Kalimulhaq\Rememberry\Database\RememberingBuilder;
use Kalimulhaq\Rememberry\Support\QueryTables;
use Kalimulhaq\Rememberry\Tests\Fixtures\Models\Article;
use Kalimulhaq\Rememberry\Tests\Fixtures\Models\Author;
use Kalimulhaq\Rememberry\Tests\TestCase;

/**
 * Covers finding every table a query builder reads, and knowing when that is not possible.
 */
class QueryTablesTest extends TestCase
{
    private function builder(string $table): RememberingBuilder
    {
        $connection = DB::connection();

        return (new RememberingBuilder($connection, $connection->getQueryGrammar(), $connection->getPostProcessor()))->from($table);
    }

    /**
     * @return list<string>|null
     */
    private function tables(Builder $query): ?array
    {
        $tables = QueryTables::of($query, $query instanceof RememberingBuilder ? $query->knownSubQueries() : []);

        if ($tables !== null) {
            sort($tables);
        }

        return $tables;
    }

    private function plain(): Builder
    {
        return DB::table('plain');
    }

    // ── the tables a builder names ───────────────────────────────────────────

    public function test_the_from_table(): void
    {
        $this->assertSame(['users'], $this->tables($this->builder('users')));
    }

    public function test_an_alias_is_not_part_of_the_name(): void
    {
        $this->assertSame(['users'], $this->tables($this->builder('users as u')));
        $this->assertSame(['users'], $this->tables($this->builder('users AS u')));
    }

    public function test_a_schema_in_the_name_is_dropped(): void
    {
        $this->assertSame(['users'], $this->tables($this->builder('public.users')));
    }

    public function test_joins(): void
    {
        $query = $this->builder('users')
            ->join('posts', 'posts.user_id', '=', 'users.id')
            ->leftJoin('tags as t', fn ($join) => $join->on('t.id', '=', 'posts.tag_id'))
            ->crossJoin('colors');

        $this->assertSame(['colors', 'posts', 'tags', 'users'], $this->tables($query));
    }

    public function test_exists_and_not_exists_conditions(): void
    {
        $query = $this->builder('users')
            ->whereExists(fn ($sub) => $sub->from('posts')->whereColumn('posts.user_id', 'users.id'))
            ->whereNotExists(fn ($sub) => $sub->from('bans')->whereColumn('bans.user_id', 'users.id'));

        $this->assertSame(['bans', 'posts', 'users'], $this->tables($query));
    }

    public function test_nested_conditions(): void
    {
        $query = $this->builder('users')->where(function ($nested) {
            $nested->where('a', 1)->orWhereExists(fn ($sub) => $sub->from('posts'));
        });

        $this->assertSame(['posts', 'users'], $this->tables($query));
    }

    public function test_a_comparison_with_a_sub_select(): void
    {
        $query = $this->builder('users')->where('score', '>', fn ($sub) => $sub->from('limits')->select('max'));

        $this->assertSame(['limits', 'users'], $this->tables($query));
    }

    public function test_where_in_with_a_closure_and_with_a_builder(): void
    {
        $closure = $this->builder('users')->whereIn('id', fn ($sub) => $sub->select('user_id')->from('posts'));
        $builder = $this->builder('users')->whereNotIn('id', $this->builder('bans')->select('user_id'));

        $this->assertSame(['posts', 'users'], $this->tables($closure));
        $this->assertSame(['bans', 'users'], $this->tables($builder));
    }

    public function test_unions(): void
    {
        $query = $this->builder('users')->select('id')->union($this->builder('admins')->select('id'))->unionAll($this->builder('guests')->select('id'));

        $this->assertSame(['admins', 'guests', 'users'], $this->tables($query));
    }

    public function test_a_select_sub_select(): void
    {
        $query = $this->builder('users')->selectSub($this->builder('posts')->selectRaw('count(*)')->whereColumn('posts.user_id', 'users.id'), 'posts_count');

        $this->assertSame(['posts', 'users'], $this->tables($query));
    }

    public function test_a_from_sub_select(): void
    {
        $query = $this->builder('x')->fromSub($this->builder('posts')->select('user_id'), 'p');

        $this->assertSame(['posts'], $this->tables($query));
    }

    public function test_a_join_sub_select(): void
    {
        $query = $this->builder('users')->joinSub($this->builder('posts')->select('user_id'), 'p', 'p.user_id', '=', 'users.id');

        $this->assertSame(['posts', 'users'], $this->tables($query));
    }

    public function test_an_order_by_a_sub_select(): void
    {
        $query = $this->builder('users')->orderBy($this->builder('posts')->select('created_at')->limit(1));

        $this->assertSame(['posts', 'users'], $this->tables($query));
    }

    public function test_a_sub_select_inside_a_sub_select(): void
    {
        $inner = $this->builder('bans')->select('user_id');
        $middle = $this->builder('posts')->select('user_id')->whereIn('user_id', $inner);
        $query = $this->builder('users')->whereIn('id', $middle);

        $this->assertSame(['bans', 'posts', 'users'], $this->tables($query));
    }

    public function test_an_eloquent_builder_given_as_a_sub_select(): void
    {
        $query = $this->builder('articles')->whereIn('author_id', Author::query()->select('id'));

        $this->assertSame(['articles', 'authors'], $this->tables($query));
    }

    public function test_a_relation_given_as_a_sub_select_adds_its_scopes(): void
    {
        $author = new Author;
        $author->id = 1;

        $query = $this->builder('x')->whereIn('id', $author->articles()->select('id'));

        $this->assertSame(['articles', 'x'], $this->tables($query));
    }

    public function test_a_model_query_with_where_has_and_with_count(): void
    {
        $this->assertSame(['articles', 'authors'], $this->tables(Author::query()->whereHas('articles')->getQuery()));
        $this->assertSame(['articles', 'authors'], $this->tables(Author::query()->withCount('articles')->getQuery()));
        $this->assertSame(['articles', 'authors'], $this->tables(Article::query()->whereHas('author')->getQuery()));
    }

    public function test_a_table_is_listed_once(): void
    {
        $query = $this->builder('users')->join('users as u2', 'u2.id', '=', 'users.parent_id');

        $this->assertSame(['users'], $this->tables($query));
    }

    public function test_a_raw_expression_without_a_select_is_fine(): void
    {
        $query = $this->builder('users')->selectRaw('count(*) as total')->whereRaw('length(name) > ?', [3])->orderByRaw('lower(name)')->groupByRaw('name')->havingRaw('count(*) > 1');

        $this->assertSame(['users'], $this->tables($query));
    }

    // ── when the tables cannot be known ──────────────────────────────────────

    public function test_a_raw_select_in_a_condition_is_unknown(): void
    {
        $this->assertNull($this->tables($this->builder('users')->whereRaw('id in (select user_id from posts)')));
    }

    public function test_a_raw_select_in_a_column_is_unknown(): void
    {
        $this->assertNull($this->tables($this->builder('users')->selectRaw('(select count(*) from posts) as n')));
    }

    public function test_a_raw_select_in_an_order_having_or_group_is_unknown(): void
    {
        $this->assertNull($this->tables($this->builder('users')->orderByRaw('(select 1 from posts)')));
        $this->assertNull($this->tables($this->builder('users')->havingRaw('(select 1 from posts) = 1')));
        $this->assertNull($this->tables($this->builder('users')->groupByRaw('(select 1 from posts)')));
    }

    public function test_a_raw_select_next_to_a_made_sub_select_is_still_unknown(): void
    {
        $query = $this->builder('users')
            ->selectSub($this->builder('posts')->select('id'), 'p')
            ->whereRaw('id in (select user_id from bans)');

        $this->assertNull($this->tables($query));
    }

    public function test_a_raw_table_is_unknown(): void
    {
        $this->assertNull($this->tables($this->builder('x')->fromRaw('users')));
        $this->assertNull($this->tables($this->builder('users')->join(DB::raw('posts'), 'posts.user_id', '=', 'users.id')));
    }

    public function test_a_raw_table_next_to_a_made_sub_select_is_unknown(): void
    {
        $query = $this->builder('x')->fromRaw('('.$this->builder('posts')->select('id')->toSql().') as p, other');

        $this->assertNull($this->tables($query));
    }

    public function test_a_sub_select_given_as_text_is_unknown(): void
    {
        $this->assertNull($this->tables($this->builder('users')->whereIn('id', fn ($sub) => $sub->fromRaw('posts')->select('user_id'))));
    }

    public function test_a_sub_select_made_by_a_builder_that_does_not_record_is_unknown_when_it_nests_another(): void
    {
        $inner = $this->plain()->select('id');
        $middle = $this->plain()->select('id')->whereIn('id', $inner);
        $query = $this->builder('users')->whereIn('id', $middle);

        $this->assertNull($this->tables($query));
    }

    public function test_a_plain_builder_with_only_names_is_known(): void
    {
        $this->assertSame(['plain'], $this->tables($this->plain()));
        $this->assertSame(['plain', 'posts'], $this->tables($this->plain()->join('posts', 'posts.id', '=', 'plain.id')));
    }

    public function test_a_query_without_a_table_has_no_tables(): void
    {
        $this->assertSame([], $this->tables((new RememberingBuilder(DB::connection(), DB::connection()->getQueryGrammar(), DB::connection()->getPostProcessor()))->selectRaw('1')));
    }

    public function test_the_builder_records_a_sub_select_when_it_makes_it(): void
    {
        $query = $this->builder('users')->selectSub($this->builder('posts')->select('id'), 'p');

        $this->assertSame([['posts']], array_values($query->knownSubQueries()));
    }

    public function test_the_builder_records_a_sub_select_it_cannot_know_as_unknown(): void
    {
        $query = $this->builder('users')->selectSub('select 1 from posts', 'p');

        $this->assertSame([null], array_values($query->knownSubQueries()));
    }

    public function test_a_clone_keeps_the_record(): void
    {
        $query = $this->builder('users')->selectSub($this->builder('posts')->select('id'), 'p');

        $this->assertSame($query->knownSubQueries(), $query->clone()->knownSubQueries());
        $this->assertSame(['posts', 'users'], $this->tables($query->clone()));
    }
}
