<?php

namespace Kalimulhaq\Rememberry\Tests\Feature\QueryCache;

use Illuminate\Auth\GenericUser;
use Kalimulhaq\Rememberry\Tests\Fixtures\Models\Article;

/**
 * Covers who a cached query result is served to: everyone by default, one user when asked.
 */
class ScopeTest extends QueryCacheCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->seedArticles();
    }

    private function actAs(int $id): void
    {
        $this->actingAs(new GenericUser(['id' => $id]));
    }

    public function test_two_users_share_one_entry_by_default(): void
    {
        $this->actAs(1);
        Article::query()->cached()->get();
        $this->actAs(2);
        Article::query()->cached()->get();
        $this->app['auth']->forgetGuards();
        Article::query()->cached()->get();

        $this->assertSame(1, $this->reads());
    }

    public function test_each_user_has_an_entry_with_shared_false(): void
    {
        $this->actAs(1);
        Article::query()->cached(shared: false)->get();
        Article::query()->cached(shared: false)->get();
        $this->actAs(2);
        Article::query()->cached(shared: false)->get();
        $this->app['auth']->forgetGuards();
        Article::query()->cached(shared: false)->get();
        Article::query()->cached(shared: false)->get();

        $this->assertSame(3, $this->reads());
    }

    public function test_a_shared_entry_and_a_per_user_entry_do_not_mix(): void
    {
        $this->actAs(1);
        Article::query()->cached()->get();
        Article::query()->cached(shared: false)->get();

        $this->assertSame(2, $this->reads());
    }

    public function test_a_write_drops_the_entries_of_every_user(): void
    {
        $this->actAs(1);
        Article::query()->cached(shared: false)->get();
        $this->actAs(2);
        Article::query()->cached(shared: false)->get();

        Article::create(['title' => 'Fourth']);
        $this->forgetSql();

        $this->actAs(1);
        $this->assertCount(4, Article::query()->cached(shared: false)->get());
        $this->actAs(2);
        $this->assertCount(4, Article::query()->cached(shared: false)->get());
        $this->assertSame(2, $this->reads());
    }

    public function test_shared_and_a_window_can_be_given_together(): void
    {
        $this->actAs(1);
        Article::query()->cached(300, shared: false)->get();
        $this->travelSeconds(200);
        Article::query()->cached(300, shared: false)->get();

        $this->assertSame(1, $this->reads());
    }
}
