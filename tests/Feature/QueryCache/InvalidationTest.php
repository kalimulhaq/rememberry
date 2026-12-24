<?php

namespace Kalimulhaq\Rememberry\Tests\Feature\QueryCache;

use Closure;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Kalimulhaq\Rememberry\Support\Facades\Rememberry;
use Kalimulhaq\Rememberry\Support\QueryNamespaces;
use Kalimulhaq\Rememberry\Tests\Fixtures\Models\Article;
use Kalimulhaq\Rememberry\Tests\Fixtures\Models\Author;
use Kalimulhaq\Rememberry\Tests\Fixtures\Models\Tag;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Covers what starts new entries: every kind of write, every table a query reads, and the manual
 * ways (`bumpTable()`, `rememberry:clear queries`).
 */
class InvalidationTest extends QueryCacheCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->seedArticles();
    }

    private function titles(): array
    {
        return Article::query()->cached()->orderBy('id')->pluck('title')->all();
    }

    // ── every kind of write ──────────────────────────────────────────────────

    /**
     * @return array<string, array{0: Closure, 1: list<string>}>
     */
    public static function writes(): array
    {
        return [
            'model create' => [fn () => Article::create(['title' => 'Fourth']), ['First', 'Second', 'Third', 'Fourth']],
            'model update' => [fn () => Article::query()->find(1)->update(['title' => 'Changed']), ['Changed', 'Second', 'Third']],
            'model save' => [function () {
                $article = Article::query()->find(1);
                $article->title = 'Saved';
                $article->save();
            }, ['Saved', 'Second', 'Third']],
            'model delete (soft)' => [fn () => Article::query()->find(1)->delete(), ['Second', 'Third']],
            'model force delete' => [fn () => Article::query()->find(1)->forceDelete(), ['Second', 'Third']],
            'increment' => [fn () => Article::query()->find(1)->increment('views'), ['First', 'Second', 'Third']],
            'query update' => [fn () => Article::query()->where('id', 1)->update(['title' => 'Q']), ['Q', 'Second', 'Third']],
            'query delete' => [fn () => Article::query()->where('id', 1)->delete(), ['Second', 'Third']],
            'DB::table insert' => [fn () => DB::table('articles')->insert(['title' => 'Raw']), ['First', 'Second', 'Third', 'Raw']],
            'DB::table update' => [fn () => DB::table('articles')->where('id', 1)->update(['title' => 'T']), ['T', 'Second', 'Third']],
            'DB::table delete' => [fn () => DB::table('articles')->where('id', 1)->delete(), ['Second', 'Third']],
            'DB::table upsert' => [fn () => DB::table('articles')->upsert([['id' => 1, 'title' => 'Up', 'views' => 0]], ['id'], ['title']), ['Up', 'Second', 'Third']],
            'DB::table insertUsing' => [fn () => DB::table('articles')->insertUsing(['title'], DB::table('authors')->select('name')), ['First', 'Second', 'Third', 'Ada', 'Bob']],
            'DB::table truncate' => [fn () => DB::table('articles')->truncate(), []],
            'raw update statement' => [fn () => DB::statement('update rememberry_articles set title = ? where id = 1', ['S']), ['S', 'Second', 'Third']],
            'raw insert statement' => [fn () => DB::insert('insert into rememberry_articles (title) values (?)', ['I']), ['First', 'Second', 'Third', 'I']],
            'raw delete statement' => [fn () => DB::delete('delete from rememberry_articles where id = 1'), ['Second', 'Third']],
            'raw replace statement' => [fn () => DB::statement('replace into rememberry_articles (id, title) values (1, ?)', ['R']), ['R', 'Second', 'Third']],
            'raw schema change' => [fn () => DB::statement('alter table rememberry_articles add column extra text null'), ['First', 'Second', 'Third']],
        ];
    }

    #[DataProvider('writes')]
    public function test_a_write_starts_new_entries_for_the_table(Closure $write, array $expected): void
    {
        $this->assertSame(['First', 'Second', 'Third'], $this->titles());
        $this->assertSame(['First', 'Second', 'Third'], $this->titles());
        $this->assertSame(1, $this->reads());

        $write();

        $this->assertSame($expected, $this->titles());
    }

    public function test_the_next_read_after_a_write_is_remembered_again(): void
    {
        $this->titles();
        Article::create(['title' => 'Fourth']);
        $this->forgetSql();

        $this->titles();
        $this->titles();

        $this->assertSame(1, $this->reads());
    }

    public function test_a_write_to_another_table_leaves_the_entry_alone(): void
    {
        $this->titles();
        $this->forgetSql();

        Author::create(['name' => 'Cy']);
        Tag::create(['name' => 'php']);
        $this->titles();

        $this->assertSame(0, $this->reads());
    }

    public function test_a_select_does_not_start_new_entries(): void
    {
        $this->titles();
        $this->forgetSql();

        DB::select('select * from rememberry_articles');
        Article::query()->get();
        $this->titles();

        $this->assertSame(2, $this->totalReads(), 'only the two live reads reached the database');
    }

    public function test_an_update_that_changes_no_row_still_starts_new_entries(): void
    {
        $this->titles();

        Article::query()->where('id', 999)->update(['title' => 'x']);
        $this->forgetSql();
        $this->titles();

        $this->assertSame(1, $this->reads());
    }

    // ── every table a query reads ────────────────────────────────────────────

    /**
     * Each query reads `articles` and `authors`, one of them only inside a join, a sub-select or a union.
     *
     * @return array<string, array{0: Closure}>
     */
    public static function queries(): array
    {
        return [
            'join' => [fn () => Article::query()->cached()->join('authors', 'authors.id', '=', 'articles.author_id')->select('articles.title', 'authors.name')->orderBy('articles.id')->get()->map(fn ($row) => $row->title.'/'.$row->name)->all()],
            'left join closure' => [fn () => Article::query()->cached()->leftJoin('authors', fn ($join) => $join->on('authors.id', '=', 'articles.author_id'))->select('articles.title', 'authors.name')->orderBy('articles.id')->get()->map(fn ($row) => $row->title.'/'.$row->name)->all()],
            'joinSub' => [fn () => Article::query()->cached()->joinSub(DB::table('authors')->select('id', 'name'), 'people', 'people.id', '=', 'articles.author_id')->select('articles.title', 'people.name')->orderBy('articles.id')->get()->map(fn ($row) => $row->title.'/'.$row->name)->all()],
            'whereHas' => [fn () => Article::query()->cached()->whereHas('author', fn ($query) => $query->where('name', 'like', '%a%'))->orderBy('id')->pluck('title')->all()],
            'whereIn query' => [fn () => Article::query()->cached()->whereIn('author_id', Author::query()->select('id')->where('name', 'like', '%a%'))->orderBy('id')->pluck('title')->all()],
            'whereIn closure' => [fn () => Article::query()->cached()->whereIn('author_id', fn ($query) => $query->select('id')->from('authors')->where('name', 'like', '%a%'))->orderBy('id')->pluck('title')->all()],
            'whereExists' => [fn () => Article::query()->cached()->whereExists(fn ($query) => $query->from('authors')->whereColumn('authors.id', 'articles.author_id')->where('name', 'like', '%a%'))->orderBy('id')->pluck('title')->all()],
            'nested where' => [fn () => Article::query()->cached()->where(fn ($query) => $query->whereIn('author_id', fn ($sub) => $sub->select('id')->from('authors')))->orderBy('id')->pluck('title')->all()],
            'selectSub' => [fn () => Article::query()->cached()->select('title')->selectSub(Author::query()->select('name')->whereColumn('authors.id', 'articles.author_id'), 'author_name')->orderBy('id')->pluck('author_name')->all()],
            'withCount' => [fn () => Author::query()->cached()->withCount('articles')->orderBy('id')->pluck('articles_count')->all()],
            'orderBy sub' => [fn () => Article::query()->cached()->orderBy(Author::query()->select('name')->whereColumn('authors.id', 'articles.author_id'))->orderBy('id')->pluck('title')->all()],
            'fromSub' => [fn () => Author::query()->cached()->fromSub(Article::query()->select('author_id'), 'a')->join('authors', 'authors.id', '=', 'a.author_id')->pluck('name')->all()],
            'union' => [fn () => Article::query()->cached()->select('title')->union(Author::query()->select('name'))->pluck('title')->all()],
        ];
    }

    #[DataProvider('queries')]
    public function test_a_write_to_any_table_a_query_reads_makes_it_a_miss(Closure $query): void
    {
        $query();
        $query();
        $this->assertSame(1, $this->totalReads(), 'the second call is a hit');

        Author::query()->find(1)->update(['name' => 'Zed']);
        $this->forgetSql();
        $query();
        $this->assertSame(1, $this->totalReads(), 'a write to authors is seen');

        $query();
        $this->assertSame(1, $this->totalReads(), 'and the result is remembered again');

        Article::create(['title' => 'Fourth', 'author_id' => 2]);
        $this->forgetSql();
        $query();
        $this->assertSame(1, $this->totalReads(), 'a write to articles is seen');
    }

    public function test_a_joined_query_is_a_hit_until_a_table_changes(): void
    {
        $query = fn () => Article::query()->cached()
            ->join('authors', 'authors.id', '=', 'articles.author_id')
            ->select('articles.title', 'authors.name')
            ->orderBy('articles.id')
            ->get();

        $query();
        $query();
        $this->assertSame(1, $this->reads());

        Author::query()->find(2)->update(['name' => 'Robert']);

        $this->assertSame('Robert', $query()->last()->name);
        $this->assertSame(2, $this->reads());
    }

    public function test_a_pivot_change_is_seen_by_a_relation_read(): void
    {
        $article = Article::query()->find(1);
        $php = Tag::create(['name' => 'php']);
        $laravel = Tag::create(['name' => 'laravel']);

        $article->tags()->sync([$php->id]);

        $this->assertSame(['php'], Article::query()->find(1)->tags->pluck('name')->all());
        $this->assertSame(['php'], Article::query()->find(1)->tags->pluck('name')->all());

        $article->tags()->sync([$php->id, $laravel->id]);

        $this->assertEqualsCanonicalizing(['php', 'laravel'], Article::query()->find(1)->tags->pluck('name')->all());

        $article->tags()->detach($php->id);

        $this->assertSame(['laravel'], Article::query()->find(1)->tags->pluck('name')->all());
    }

    // ── the manual ways ──────────────────────────────────────────────────────

    public function test_a_change_the_package_cannot_see_stays_hidden_until_the_table_is_bumped(): void
    {
        $this->titles();

        // A write on the PDO itself does not go through the connection, so no event is fired.
        DB::connection()->getPdo()->exec("update rememberry_articles set title = 'Outside' where id = 1");

        $this->assertSame('First', $this->titles()[0]);

        Rememberry::bumpTable('articles');

        $this->assertSame('Outside', $this->titles()[0]);
    }

    public function test_bump_table_adds_the_table_prefix_and_leaves_other_tables_alone(): void
    {
        $this->titles();
        Author::query()->cached()->get();
        $this->forgetSql();

        Rememberry::bumpTable('articles');

        $this->titles();
        Author::query()->cached()->get();

        $this->assertSame(1, $this->reads('articles'));
        $this->assertSame(0, $this->reads('authors'));
    }

    public function test_bump_table_takes_a_connection_name(): void
    {
        $this->titles();
        $this->forgetSql();

        Rememberry::bumpTable('articles', 'testing');

        $this->titles();

        $this->assertSame(1, $this->reads());
    }

    public function test_the_clear_command_starts_new_entries_for_every_query(): void
    {
        $this->titles();
        Author::query()->cached()->get();
        $this->forgetSql();

        $this->assertSame(0, Artisan::call('rememberry:clear', ['namespace' => 'queries']));

        $this->titles();
        Author::query()->cached()->get();

        $this->assertSame(1, $this->reads('articles'));
        $this->assertSame(1, $this->reads('authors'));
    }

    public function test_the_clear_command_does_not_touch_other_namespaces(): void
    {
        Rememberry::remember('stats', [], fn () => 'one', shared: true);

        Artisan::call('rememberry:clear', ['namespace' => 'queries']);

        $this->assertSame('one', Rememberry::remember('stats', [], fn () => 'two', shared: true));
    }

    public function test_version_is_stable_until_the_namespace_is_bumped(): void
    {
        $one = Rememberry::version('queries.x');

        $this->assertSame($one, Rememberry::version('queries.x'));

        Rememberry::bump('queries.x');

        $this->assertNotSame($one, Rememberry::version('queries.x'));
    }

    // ── config ───────────────────────────────────────────────────────────────

    public function test_watch_writes_off_leaves_the_entry_in_place_until_it_expires(): void
    {
        config()->set('rememberry.queries.watch_writes', false);

        $this->titles();
        Article::create(['title' => 'Fourth']);

        $this->assertCount(3, $this->titles());

        $this->travelSeconds(61);

        $this->assertCount(4, $this->titles());
    }

    public function test_watch_writes_off_still_lets_bump_table_start_new_entries(): void
    {
        config()->set('rememberry.queries.watch_writes', false);

        $this->titles();
        Article::create(['title' => 'Fourth']);
        Rememberry::bumpTable('articles');

        $this->assertCount(4, $this->titles());
    }

    public function test_watch_writes_can_be_switched_back_on_at_runtime(): void
    {
        config()->set('rememberry.queries.watch_writes', false);
        $this->titles();
        config()->set('rememberry.queries.watch_writes', true);

        Article::create(['title' => 'Fourth']);

        $this->assertCount(4, $this->titles());
    }

    public function test_an_excluded_table_is_never_cached(): void
    {
        config()->set('rememberry.queries.exclude', ['articles']);

        $this->titles();
        $this->titles();

        $this->assertSame(2, $this->reads());
    }

    public function test_an_excluded_table_makes_a_join_with_it_live_too(): void
    {
        config()->set('rememberry.queries.exclude', ['authors']);

        $query = fn () => Article::query()->cached()->join('authors', 'authors.id', '=', 'articles.author_id')->get();
        $query();
        $query();

        $this->assertSame(2, $this->reads());
    }

    public function test_the_exclude_list_ignores_case_and_the_table_prefix_is_not_written(): void
    {
        config()->set('rememberry.queries.exclude', ['Articles']);

        $this->titles();
        $this->titles();

        $this->assertSame(2, $this->reads());
    }

    public function test_the_kill_switch_runs_every_query_and_stores_nothing(): void
    {
        config()->set('rememberry.enabled', false);

        $this->titles();
        $this->titles();
        $this->assertSame(2, $this->reads());

        Tag::query()->get();
        $this->assertNull(
            cache()->store('array-serialized')->get('rememberry:version:'.QueryNamespaces::table('testing', ':memory:', 'rememberry_tags')),
            'the cache store was not touched',
        );

        config()->set('rememberry.enabled', true);
        $this->forgetSql();

        $this->titles();
        $this->titles();

        $this->assertSame(1, $this->reads(), 'the first call after switching on is a miss, so nothing was stored');
    }

    public function test_query_config_defaults(): void
    {
        $this->assertSame(60, config('rememberry.queries.fresh'));
        $this->assertSame(1000, config('rememberry.queries.max_rows'));
        $this->assertSame([], config('rememberry.queries.exclude'));
        $this->assertTrue(config('rememberry.queries.watch_writes'));
    }
}
