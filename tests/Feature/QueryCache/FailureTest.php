<?php

namespace Kalimulhaq\Rememberry\Tests\Feature\QueryCache;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Kalimulhaq\Rememberry\Rememberry;
use Kalimulhaq\Rememberry\Tests\Fixtures\Models\Article;
use RuntimeException;

/**
 * Covers a cache that fails: a write must succeed, and a stored value the package did not make must
 * not be served as a result.
 */
class FailureTest extends QueryCacheCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->seedArticles();
    }

    /**
     * Makes every bump fail, the way a cache store that is down does.
     */
    private function failBumps(): void
    {
        $this->app->bind(Rememberry::class, function ($app) {
            return new class($app['cache'], $app['config'], $app) extends Rememberry
            {
                public int $failures = 0;

                public function bump(string $namespace): void
                {
                    throw new RuntimeException('cache is down');
                }
            };
        });

        $this->app->forgetScopedInstances();
    }

    public function test_a_write_outside_a_transaction_succeeds_when_the_bump_fails(): void
    {
        Exceptions::fake();
        $this->failBumps();

        $article = Article::create(['title' => 'Fourth']);

        $this->assertTrue($article->exists);
        $this->assertSame(4, DB::table('articles')->count());
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'cache is down');
    }

    public function test_a_commit_succeeds_when_the_bump_fails(): void
    {
        Exceptions::fake();
        $this->failBumps();

        DB::transaction(function () {
            Article::create(['title' => 'Fourth']);
            Article::create(['title' => 'Fifth']);
        });

        $this->assertSame(5, DB::table('articles')->count());
        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_every_namespace_is_tried_and_the_guard_is_released_after_a_failure(): void
    {
        Exceptions::fake();
        $this->failBumps();

        DB::transaction(function () {
            Article::create(['title' => 'Fourth']);
            DB::table('authors')->insert(['name' => 'Cy']);
        });

        Exceptions::assertReportedCount(2);

        Article::create(['title' => 'Fifth']);

        Exceptions::assertReportedCount(3);
    }

    public function test_a_stored_value_of_another_shape_is_not_served_as_a_result(): void
    {
        $this->app->bind(Rememberry::class, function ($app) {
            return new class($app['cache'], $app['config'], $app) extends Rememberry
            {
                public function remember(string $namespace, array $parts, \Closure $callback, bool $shared = false, ?int $fresh = null, ?int $stale = null, ?bool $cacheNull = null): mixed
                {
                    return $namespace === 'queries' ? ['something' => 'else'] : parent::remember($namespace, $parts, $callback, $shared, $fresh, $stale, $cacheNull);
                }
            };
        });

        $this->assertCount(3, Article::query()->cached()->get());
        $this->assertTrue(Article::query()->cached()->exists());
        $this->assertSame(3, Article::query()->cached()->count());
    }
}
