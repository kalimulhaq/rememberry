<?php

namespace Kalimulhaq\Rememberry\Tests\Feature\QueryCache;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Kalimulhaq\Rememberry\Tests\Fixtures\Models\Article;
use Kalimulhaq\Rememberry\Tests\Fixtures\Models\Author;
use Kalimulhaq\Rememberry\Tests\Fixtures\Models\SplitArticle;
use Kalimulhaq\Rememberry\Tests\Fixtures\Stores\HookedLockStore;

/**
 * Covers the queries that must run on the database every time, and nothing of them is stored.
 */
class LivePathsTest extends QueryCacheCase
{
    private string $primaryFile = '';

    private string $replicaFile = '';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $this->primaryFile = sys_get_temp_dir().'/rememberry-primary-'.bin2hex(random_bytes(6)).'.sqlite';
        $this->replicaFile = sys_get_temp_dir().'/rememberry-replica-'.bin2hex(random_bytes(6)).'.sqlite';

        touch($this->primaryFile);
        touch($this->replicaFile);

        $app['config']->set('database.connections.split', [
            'driver' => 'sqlite',
            'database' => $this->primaryFile,
            'prefix' => 'rememberry_',
            'read' => ['database' => $this->replicaFile],
            'write' => ['database' => $this->primaryFile],
        ]);
    }

    protected function tearDown(): void
    {
        DB::purge('split');

        foreach ([$this->primaryFile, $this->replicaFile] as $file) {
            if ($file !== '' && is_file($file)) {
                unlink($file);
            }
        }

        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedArticles();
    }

    // ── the query itself asks to run live ────────────────────────────────────

    public function test_a_locking_read_is_never_cached(): void
    {
        Article::query()->cached()->lock()->get();
        Article::query()->cached()->lock()->get();
        Article::query()->cached()->lockForUpdate()->first();
        Article::query()->cached()->sharedLock()->first();

        $this->assertSame(4, $this->reads());
    }

    public function test_a_lock_set_on_the_builder_itself_is_never_cached(): void
    {
        $query = function () {
            $query = Article::query()->cached();
            $query->getQuery()->lock = 'for update';

            return $query->get();
        };

        $query();
        $query();

        $this->assertSame(2, $this->reads());
    }

    public function test_a_read_on_the_write_connection_is_never_cached(): void
    {
        Article::query()->cached()->useWritePdo()->get();
        Article::query()->cached()->useWritePdo()->get();

        $this->assertSame(2, $this->reads());
    }

    public function test_pretend_mode_runs_nothing_and_stores_nothing(): void
    {
        DB::pretend(function () {
            Article::query()->cached()->get();
            Article::query()->cached()->get();
        });
        $this->forgetSql();

        $rows = Article::query()->cached()->get();
        Article::query()->cached()->get();

        $this->assertCount(3, $rows, 'an empty pretend result was not stored');
        $this->assertSame(1, $this->reads());
    }

    public function test_a_write_in_pretend_mode_does_not_start_new_entries(): void
    {
        Article::query()->cached()->get();

        DB::pretend(fn () => Article::query()->where('id', 1)->update(['title' => 'x']));
        $this->forgetSql();

        Article::query()->cached()->get();

        $this->assertSame(0, $this->reads());
    }

    // ── a table cannot be known ──────────────────────────────────────────────

    public function test_a_raw_sub_select_the_builder_did_not_make_is_never_cached(): void
    {
        $query = fn () => Author::query()->cached()->whereRaw('id in (select author_id from rememberry_articles)')->get();
        $query();
        $query();

        $this->assertSame(2, $this->reads('authors'));
    }

    public function test_a_raw_select_column_with_a_sub_select_is_never_cached(): void
    {
        $query = fn () => Author::query()->cached()->selectRaw('rememberry_authors.*, (select count(*) from rememberry_articles) as total')->get();
        $query();
        $query();

        $this->assertSame(2, $this->reads('authors'));
    }

    public function test_a_raw_table_is_never_cached(): void
    {
        $query = fn () => Author::query()->cached()->fromRaw('rememberry_authors')->get();
        $query();
        $query();

        $this->assertSame(2, $this->totalReads());
    }

    public function test_a_raw_join_table_is_never_cached(): void
    {
        $query = fn () => Author::query()->cached()->join(DB::raw('rememberry_articles'), 'articles.author_id', '=', 'authors.id')->get();
        $query();
        $query();

        $this->assertSame(2, $this->reads('authors'));
    }

    public function test_a_count_condition_on_a_relation_is_never_cached(): void
    {
        $query = fn () => Author::query()->cached()->has('articles', '>', 1)->get();
        $query();
        $query();

        $this->assertSame(2, $this->reads('authors'));
    }

    public function test_a_raw_order_that_reads_a_table_is_never_cached(): void
    {
        $query = fn () => Author::query()->cached()->orderByRaw('(select count(*) from rememberry_articles) desc')->get();
        $query();
        $query();

        $this->assertSame(2, $this->reads('authors'));
    }

    public function test_a_raw_expression_without_a_select_is_still_cached(): void
    {
        $query = fn () => Author::query()->cached()->whereRaw('length(name) > ?', [2])->selectRaw('rememberry_authors.*, upper(name) as shout')->get();
        $query();
        $query();

        $this->assertSame(1, $this->reads('authors'));
    }

    public function test_a_query_without_a_table_is_never_cached(): void
    {
        $query = fn () => DB::query()->selectRaw('1 as one')->get();

        $this->assertSame(1, $query()[0]->one);
        $this->assertCount(0, array_filter($this->sql, fn ($sql) => str_contains($sql, 'cache')));
    }

    public function test_a_random_order_is_never_cached(): void
    {
        Article::query()->cached()->inRandomOrder()->get();
        Article::query()->cached()->inRandomOrder()->get();
        Article::query()->cached()->orderByRaw('random()')->limit(1)->get();

        $this->assertSame(3, $this->reads());
    }

    public function test_a_random_order_is_found_in_every_spelling_and_in_a_union_order(): void
    {
        $detect = function (array $orders, string $property = 'orders'): bool {
            $query = Article::query()->cached()->getQuery();
            $query->{$property} = $orders;

            return (new \ReflectionMethod($query, 'ordersAtRandom'))->invoke($query);
        };

        foreach (['RANDOM()', 'rand()', 'RAND(5)', 'NEWID()', 'random ()'] as $sql) {
            $this->assertTrue($detect([['type' => 'Raw', 'sql' => $sql]]), $sql);
            $this->assertTrue($detect([['type' => 'Raw', 'sql' => $sql]], 'unionOrders'), $sql.' in a union');
        }

        $this->assertFalse($detect([['column' => 'views', 'direction' => 'asc']]));
        $this->assertFalse($detect([['type' => 'Raw', 'sql' => 'lower(title)']]));
        $this->assertFalse($detect([['type' => 'Raw', 'sql' => 'operand_count desc']]));
    }

    public function test_an_order_by_a_column_named_like_random_is_cached(): void
    {
        $query = fn () => Article::query()->cached()->orderBy('views')->get();
        $query();
        $query();

        $this->assertSame(1, $this->reads());
    }

    // ── values that cannot be a key or a stored row ──────────────────────────

    public function test_a_binary_binding_is_never_cached(): void
    {
        $query = fn () => Article::query()->cached()->where('title', "\xff\xfe\xfd")->get();
        $query();
        $query();

        $this->assertSame(2, $this->reads());
    }

    public function test_a_binary_value_in_a_row_is_never_cached(): void
    {
        DB::table('articles')->insert(['title' => "bin\xff\xfe"]);
        $this->forgetSql();

        $query = fn () => Article::query()->cached()->where('id', '>', 3)->get();

        $this->assertCount(1, $query());
        $this->assertCount(1, $query());
        $this->assertSame(2, $this->reads());
    }

    public function test_a_date_object_binding_is_never_cached(): void
    {
        $query = fn () => Article::query()->cached()->where('published_at', '>', Carbon::parse('2020-01-01'))->get();
        $query();
        $query();

        $this->assertSame(2, $this->reads());
    }

    public function test_a_date_given_as_text_is_cached(): void
    {
        $query = fn () => Article::query()->cached()->where('published_at', '>', '2020-01-01')->get();
        $query();
        $query();

        $this->assertSame(1, $this->reads());
    }

    public function test_utf8_text_in_a_row_and_a_binding_is_cached(): void
    {
        DB::table('articles')->insert(['title' => 'Grüße 世界 🌍']);
        $this->forgetSql();

        $query = fn () => Article::query()->cached()->where('title', 'Grüße 世界 🌍')->first();

        $this->assertSame('Grüße 世界 🌍', $query()->title);
        $this->assertSame('Grüße 世界 🌍', $query()->title);
        $this->assertSame(1, $this->reads());
    }

    public function test_a_null_value_and_numbers_survive_a_hit(): void
    {
        $query = fn () => Article::query()->cached()->where('id', 1)->first();
        $query();
        $article = $query();

        $this->assertSame(1, $article->author_id);
        $this->assertSame(5, $article->views);
        $this->assertNull($article->published_at);
        $this->assertNull($article->deleted_at);
    }

    // ── the size of the result ───────────────────────────────────────────────

    public function test_a_result_larger_than_max_rows_is_returned_but_not_stored(): void
    {
        config()->set('rememberry.queries.max_rows', 2);

        $this->assertCount(3, Article::query()->cached()->get());
        $this->assertCount(3, Article::query()->cached()->get());

        $this->assertSame(2, $this->reads());
    }

    public function test_a_result_of_exactly_max_rows_is_stored(): void
    {
        config()->set('rememberry.queries.max_rows', 3);

        Article::query()->cached()->get();
        Article::query()->cached()->get();

        $this->assertSame(1, $this->reads());
    }

    public function test_max_rows_zero_turns_the_limit_off(): void
    {
        config()->set('rememberry.queries.max_rows', 0);

        Article::query()->cached()->get();
        Article::query()->cached()->get();

        $this->assertSame(1, $this->reads());
    }

    public function test_an_oversized_result_leaves_a_marker_so_the_next_calls_do_not_take_the_lock(): void
    {
        $store = new HookedLockStore;
        Cache::extend('hooked', fn () => Cache::repository($store));
        config()->set('cache.stores.hooked', ['driver' => 'hooked']);
        $this->useStore('hooked');
        config()->set('rememberry.queries.max_rows', 2);

        Article::query()->cached()->get();
        $locksAfterTheFirstCall = count($store->lockNames);

        $this->assertCount(3, Article::query()->cached()->get());
        $this->assertCount(3, Article::query()->cached()->get());

        $this->assertSame(1, $locksAfterTheFirstCall, 'the first call is a cold key and takes the lock');
        $this->assertSame(1, count($store->lockNames), 'the next calls find the marker and take none');
        $this->assertSame(3, $this->reads(), 'and the query still runs live every time');
    }

    public function test_a_write_ends_the_marker_and_a_smaller_result_is_stored(): void
    {
        config()->set('rememberry.queries.max_rows', 3);
        Article::create(['title' => 'Fourth']);
        $this->forgetSql();

        Article::query()->cached()->get();
        Article::query()->cached()->get();
        $this->assertSame(2, $this->reads(), 'four rows are over the limit');

        Article::query()->find(4)->forceDelete();
        $this->forgetSql();

        Article::query()->cached()->get();
        Article::query()->cached()->get();
        $this->assertSame(1, $this->reads(), 'three rows are stored');
    }

    public function test_a_binary_row_leaves_a_marker_too(): void
    {
        DB::table('articles')->insert(['title' => "bin\xff"]);
        $store = new HookedLockStore;
        Cache::extend('hooked', fn () => Cache::repository($store));
        config()->set('cache.stores.hooked', ['driver' => 'hooked']);
        $this->useStore('hooked');

        Article::query()->cached()->where('id', '>', 3)->get();
        Article::query()->cached()->where('id', '>', 3)->get();
        Article::query()->cached()->where('id', '>', 3)->get();

        $this->assertSame(1, count($store->lockNames));
    }

    public function test_an_oversized_result_does_not_block_a_small_one_of_the_same_table(): void
    {
        config()->set('rememberry.queries.max_rows', 2);

        Article::query()->cached()->get();
        Article::query()->cached()->where('id', 1)->get();
        Article::query()->cached()->where('id', 1)->get();

        $this->assertSame(2, $this->reads());
    }

    // ── a read that fills the cache uses the primary ─────────────────────────

    private function splitTables(): void
    {
        foreach ([DB::connection('split')->getPdo(), DB::connection('split')->getReadPdo()] as $pdo) {
            $pdo->exec('create table if not exists rememberry_split_articles (id integer primary key autoincrement, title text)');
        }

        DB::connection('split')->getPdo()->exec("insert into rememberry_split_articles (title) values ('primary')");
        DB::connection('split')->getReadPdo()->exec("insert into rememberry_split_articles (title) values ('replica')");
    }

    public function test_a_read_that_fills_the_cache_reads_the_primary_not_the_replica(): void
    {
        $this->splitTables();

        $this->assertSame('replica', SplitArticle::query()->first()->title, 'a plain read uses the replica');
        $this->assertSame('primary', SplitArticle::query()->cached()->first()->title, 'a fill uses the primary');
        $this->assertSame('primary', SplitArticle::query()->cached()->first()->title, 'and the hit has the same rows');
    }

    public function test_exists_reads_the_primary_too(): void
    {
        $this->splitTables();
        DB::connection('split')->getPdo()->exec('delete from rememberry_split_articles');

        $this->assertFalse(SplitArticle::query()->cached()->exists());
        $this->assertTrue(SplitArticle::query()->exists(), 'the replica still has its row');
    }

    public function test_a_query_that_asked_for_the_primary_is_not_changed_by_a_fill(): void
    {
        $this->splitTables();

        $query = SplitArticle::query()->cached();
        $query->first();
        $query->toBase()->useWritePdo(false);

        $this->assertSame('replica', SplitArticle::query()->withoutCache()->first()->title);
    }

    public function test_writes_on_another_connection_start_entries_for_that_connection_only(): void
    {
        $this->splitTables();

        SplitArticle::query()->cached()->first();
        Article::query()->cached()->get();
        $this->forgetSql();

        DB::connection('split')->table('split_articles')->insert(['title' => 'new']);

        SplitArticle::query()->cached()->first();
        Article::query()->cached()->get();

        $this->assertSame(1, $this->reads('split_articles'));
        $this->assertSame(0, $this->reads('articles'));
    }
}
