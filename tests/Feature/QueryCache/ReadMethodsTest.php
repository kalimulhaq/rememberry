<?php

namespace Kalimulhaq\Rememberry\Tests\Feature\QueryCache;

use Kalimulhaq\Rememberry\Tests\Fixtures\Models\Article;
use Kalimulhaq\Rememberry\Tests\Fixtures\Models\Author;
use Kalimulhaq\Rememberry\Tests\Fixtures\Models\Tag;

/**
 * Covers which reads are remembered, what a hit returns, and how long a result is served.
 */
class ReadMethodsTest extends QueryCacheCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->seedArticles();
    }

    // ── each read method runs the database once ──────────────────────────────

    public function test_get_runs_the_database_once(): void
    {
        $first = Article::query()->cached()->orderBy('id')->get();
        $second = Article::query()->cached()->orderBy('id')->get();

        $this->assertSame(1, $this->reads());
        $this->assertSame(['First', 'Second', 'Third'], $second->pluck('title')->all());
        $this->assertEquals($first->toArray(), $second->toArray());
    }

    public function test_a_hit_returns_models_with_their_original_attributes(): void
    {
        Article::query()->cached()->find(1);
        $article = Article::query()->cached()->find(1);

        $this->assertInstanceOf(Article::class, $article);
        $this->assertTrue($article->exists);
        $this->assertSame('First', $article->title);
        $this->assertSame(1, $this->reads());
    }

    public function test_first_find_count_sum_and_pluck_run_the_database_once_each(): void
    {
        foreach ([
            fn () => Article::query()->cached()->orderBy('id')->first(),
            fn () => Article::query()->cached()->find(2),
            fn () => Article::query()->cached()->count(),
            fn () => Article::query()->cached()->sum('views'),
            fn () => Article::query()->cached()->pluck('title'),
        ] as $read) {
            $this->forgetSql();

            $one = $read();
            $two = $read();

            $this->assertSame(1, $this->reads());
            $this->assertEquals($one, $two);
        }
    }

    public function test_aggregates_return_the_right_value_on_a_hit(): void
    {
        Article::query()->cached()->count();
        Article::query()->cached()->sum('views');

        $this->assertSame(3, Article::query()->cached()->count());
        $this->assertEquals(30, Article::query()->cached()->sum('views'));
        $this->assertSame(2, $this->reads());
    }

    public function test_paginate_runs_the_count_and_the_page_once(): void
    {
        $first = Article::query()->cached()->orderBy('id')->paginate(2);
        $second = Article::query()->cached()->orderBy('id')->paginate(2);

        $this->assertSame(2, $this->reads());
        $this->assertSame(3, $second->total());
        $this->assertSame(['First', 'Second'], $second->getCollection()->pluck('title')->all());
        $this->assertEquals($first->toArray(), $second->toArray());
    }

    public function test_exists_runs_the_database_once(): void
    {
        $this->assertTrue(Article::query()->cached()->where('title', 'First')->exists());
        $this->assertTrue(Article::query()->cached()->where('title', 'First')->exists());

        $this->assertSame(1, $this->reads());
    }

    public function test_doesnt_exist_uses_the_same_entry(): void
    {
        $this->assertFalse(Article::query()->cached()->where('title', 'First')->doesntExist());
        $this->assertFalse(Article::query()->cached()->where('title', 'First')->doesntExist());

        $this->assertSame(1, $this->reads());
    }

    // ── an empty or falsy result is remembered too ───────────────────────────

    public function test_an_empty_result_is_remembered(): void
    {
        $this->assertCount(0, Article::query()->cached()->where('title', 'None')->get());
        $this->assertCount(0, Article::query()->cached()->where('title', 'None')->get());

        $this->assertSame(1, $this->reads());
    }

    public function test_a_false_exists_and_a_zero_count_are_remembered(): void
    {
        $this->assertFalse(Article::query()->cached()->where('title', 'None')->exists());
        $this->assertFalse(Article::query()->cached()->where('title', 'None')->exists());
        $this->assertSame(0, Article::query()->cached()->where('title', 'None')->count());
        $this->assertSame(0, Article::query()->cached()->where('title', 'None')->count());

        $this->assertSame(2, $this->reads());
    }

    public function test_a_missing_row_is_remembered(): void
    {
        $this->assertNull(Article::query()->cached()->find(999));
        $this->assertNull(Article::query()->cached()->find(999));

        $this->assertSame(1, $this->reads());
    }

    // ── what makes a different entry ─────────────────────────────────────────

    public function test_different_bindings_make_different_entries(): void
    {
        $first = Article::query()->cached()->where('title', 'First')->get();
        $second = Article::query()->cached()->where('title', 'Second')->get();

        $this->assertSame('First', $first[0]->title);
        $this->assertSame('Second', $second[0]->title);
        $this->assertSame(2, $this->reads());
    }

    public function test_different_columns_make_different_entries(): void
    {
        $all = Article::query()->cached()->orderBy('id')->first();
        $one = Article::query()->cached()->orderBy('id')->first(['title']);

        $this->assertNotNull($all->views);
        $this->assertNull($one->views);
        $this->assertSame(2, $this->reads());
    }

    // ── the default is off, and the window ───────────────────────────────────

    public function test_a_query_without_cached_always_reads_the_database(): void
    {
        Article::query()->get();
        Article::query()->get();

        $this->assertSame(2, $this->reads());
    }

    public function test_without_cache_turns_a_cached_query_off(): void
    {
        Article::query()->cached()->withoutCache()->get();
        Article::query()->cached()->withoutCache()->get();

        $this->assertSame(2, $this->reads());
    }

    public function test_a_result_is_served_for_the_configured_fresh_time_and_then_read_again(): void
    {
        config()->set('rememberry.queries.fresh', 30);

        Article::query()->cached()->get();
        $this->travelSeconds(29);
        Article::query()->cached()->get();
        $this->assertSame(1, $this->reads());

        $this->travelSeconds(2);
        Article::query()->cached()->get();
        $this->assertSame(2, $this->reads());
    }

    public function test_the_default_fresh_time_is_sixty_seconds(): void
    {
        Article::query()->cached()->get();
        $this->travelSeconds(59);
        Article::query()->cached()->get();
        $this->assertSame(1, $this->reads());

        $this->travelSeconds(2);
        Article::query()->cached()->get();
        $this->assertSame(2, $this->reads());
    }

    public function test_a_query_can_set_its_own_fresh_time(): void
    {
        config()->set('rememberry.queries.fresh', 30);

        Article::query()->cached(300)->get();
        $this->travelSeconds(200);
        Article::query()->cached(300)->get();

        $this->assertSame(1, $this->reads());

        $this->travelSeconds(101);
        Article::query()->cached(300)->get();
        $this->assertSame(2, $this->reads());
    }

    public function test_the_queries_namespace_entry_overrides_the_config_default(): void
    {
        config()->set('rememberry.queries.fresh', 30);
        config()->set('rememberry.namespaces.queries.fresh', 300);

        Article::query()->cached()->get();
        $this->travelSeconds(200);
        Article::query()->cached()->get();

        $this->assertSame(1, $this->reads());
    }

    public function test_the_time_of_a_query_beats_the_namespace_entry(): void
    {
        config()->set('rememberry.namespaces.queries.fresh', 300);

        Article::query()->cached(10)->get();
        $this->travelSeconds(11);
        Article::query()->cached(10)->get();

        $this->assertSame(2, $this->reads());
    }

    public function test_the_stale_window_of_the_package_is_not_used(): void
    {
        config()->set('rememberry.stale', 600);

        Article::query()->cached(10)->get();
        $this->travelSeconds(11);
        Article::query()->cached(10)->get();

        $this->assertSame(2, $this->reads());
    }

    // ── paths around runSelect ───────────────────────────────────────────────

    public function test_cursor_is_never_cached(): void
    {
        iterator_to_array(Article::query()->cached()->cursor());
        iterator_to_array(Article::query()->cached()->cursor());

        $this->assertSame(2, $this->reads());
    }

    public function test_chunk_reads_each_page_through_the_cache(): void
    {
        $titles = [];
        Article::query()->cached()->orderBy('id')->chunk(2, function ($articles) use (&$titles) {
            $titles = [...$titles, ...$articles->pluck('title')->all()];
        });
        $firstRun = $this->reads();

        Article::query()->cached()->orderBy('id')->chunk(2, function () {
            //
        });

        $this->assertSame(['First', 'Second', 'Third'], $titles);
        $this->assertSame($firstRun, $this->reads());
    }

    public function test_the_flag_survives_a_clone(): void
    {
        $query = Article::query()->cached()->orderBy('id');
        $copy = clone $query;

        $query->get();
        $copy->get();

        $this->assertSame(1, $this->reads());
    }

    public function test_the_flag_is_kept_by_a_scope_and_a_relation(): void
    {
        $author = Author::query()->cached()->find(1);

        $author->articles()->cached()->get();
        $author->articles()->cached()->get();

        $this->assertSame(1, $this->reads());
    }

    public function test_soft_deleted_rows_are_filtered_and_a_delete_is_seen(): void
    {
        $this->assertCount(3, Article::query()->cached()->get());
        $this->assertCount(3, Article::query()->cached()->get());
        $this->assertSame(1, $this->reads());

        Article::query()->find(1)->delete();

        $this->assertCount(2, Article::query()->cached()->get());
        $this->assertCount(3, Article::query()->cached()->withTrashed()->get());

        Article::query()->withTrashed()->find(1)->restore();

        $this->assertCount(3, Article::query()->cached()->get());
    }

    public function test_an_eager_load_is_a_query_of_its_own_and_needs_its_own_flag(): void
    {
        $load = fn () => Author::query()->cached()->with(['articles' => fn ($query) => $query->cached()])->get();

        $load();
        $this->forgetSql();

        $authors = $load();

        $this->assertSame(0, $this->reads('authors'));
        $this->assertSame(0, $this->reads('articles'));
        $this->assertCount(2, $authors->firstWhere('name', 'Ada')->articles);

        // Without the flag on the relation, only the parent query is remembered.
        Author::query()->cached()->with('articles')->get();

        $this->assertSame(0, $this->reads('authors'));
        $this->assertSame(1, $this->reads('articles'));
    }

    public function test_the_same_sql_on_two_models_shares_one_entry(): void
    {
        $this->assertSame(3, Article::query()->cached()->withTrashed()->count());
        $this->forgetSql();

        $this->assertSame(3, Article::query()->cached()->withTrashed()->count());
        $this->assertSame(0, $this->reads());
    }

    // ── the trait that caches every read ─────────────────────────────────────

    public function test_rememberable_caches_every_read_without_cached(): void
    {
        Tag::create(['name' => 'php']);
        $this->forgetSql();

        Tag::query()->get();
        Tag::query()->get();
        Tag::all();

        $this->assertSame(1, $this->reads('tags'));
    }

    public function test_without_cache_reads_the_database_on_a_rememberable_model(): void
    {
        Tag::create(['name' => 'php']);
        $this->forgetSql();

        Tag::query()->withoutCache()->get();
        Tag::query()->withoutCache()->get();

        $this->assertSame(2, $this->reads('tags'));
    }

    public function test_cached_sets_the_window_on_a_rememberable_model(): void
    {
        Tag::create(['name' => 'php']);

        Tag::query()->cached(300)->get();
        $this->travelSeconds(200);
        Tag::query()->cached(300)->get();

        $this->assertSame(1, $this->reads('tags'));
    }

    public function test_a_static_call_reaches_the_builder_methods(): void
    {
        Tag::create(['name' => 'php']);
        $this->forgetSql();

        Tag::withoutCache()->get();
        Tag::withoutCache()->get();

        $this->assertSame(2, $this->reads('tags'));
    }
}
