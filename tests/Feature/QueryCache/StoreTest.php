<?php

namespace Kalimulhaq\Rememberry\Tests\Feature\QueryCache;

use Illuminate\Support\Facades\DB;
use Kalimulhaq\Rememberry\Tests\Fixtures\Models\Article;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Covers the model query cache on every cache store the package supports.
 */
class StoreTest extends QueryCacheCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->seedArticles();
    }

    #[DataProvider('stores')]
    public function test_a_result_is_remembered_and_dropped_by_a_write(string $store): void
    {
        $this->useStore($store);

        $query = fn () => Article::query()->cached()->orderBy('id')->pluck('title')->all();

        $this->assertSame(['First', 'Second', 'Third'], $query());
        $this->assertSame(['First', 'Second', 'Third'], $query());
        $this->assertSame(1, $this->reads());

        Article::create(['title' => 'Fourth']);

        $this->assertSame(['First', 'Second', 'Third', 'Fourth'], $query());
        $this->assertSame(['First', 'Second', 'Third', 'Fourth'], $query());
        $this->assertSame(2, $this->reads());
    }

    #[DataProvider('stores')]
    public function test_every_read_method_gives_the_same_answer_on_a_hit(string $store): void
    {
        $this->useStore($store);

        $reads = [
            fn () => Article::query()->cached()->orderBy('id')->get()->toArray(),
            fn () => Article::query()->cached()->orderBy('id')->first()->toArray(),
            fn () => Article::query()->cached()->count(),
            fn () => Article::query()->cached()->where('id', 99)->exists(),
            fn () => Article::query()->cached()->orderBy('id')->paginate(2)->toArray(),
        ];

        foreach ($reads as $read) {
            $miss = $read();
            $hit = $read();

            $this->assertSame($miss, $hit);
        }
    }

    #[DataProvider('stores')]
    public function test_the_cold_key_lock_does_not_leave_a_lock_behind(string $store): void
    {
        $this->useStore($store);

        Article::query()->cached()->get();
        Article::query()->cached()->get();

        if ($store === 'database-test') {
            $this->assertSame(0, DB::table('cache_locks')->count());
        }

        $this->assertSame(1, $this->reads());
    }

    // ── the database cache store writes through the same connection ──────────

    public function test_a_bump_on_the_database_store_does_not_start_another_bump(): void
    {
        $this->useStore('database-test');
        $this->spyOnBumps();

        Article::create(['title' => 'Fourth']);

        $this->assertSame(['queries.testing._memory_.rememberry_articles'], $this->bumps);
        $this->assertTrue(
            (bool) array_filter($this->sql, fn (string $sql) => str_contains($sql, 'rememberry_cache')),
            'the version token was written to the database store',
        );
    }

    public function test_a_bump_inside_a_transaction_on_the_database_store_does_not_recurse(): void
    {
        $this->useStore('database-test');
        $this->spyOnBumps();

        DB::transaction(function () {
            Article::create(['title' => 'Fourth']);
            Article::create(['title' => 'Fifth']);
        });

        $this->assertSame(['queries.testing._memory_.rememberry_articles'], $this->bumps);
    }

    public function test_a_write_to_the_cache_table_by_the_app_still_counts_as_a_write(): void
    {
        $this->useStore('database-test');
        $this->spyOnBumps();

        DB::table('cache')->insert(['key' => 'mine', 'value' => 's:1:"x";', 'expiration' => 9999999999]);

        $this->assertSame(['queries.testing._memory_.rememberry_cache'], $this->bumps);
    }

    public function test_the_guard_is_released_after_a_bump(): void
    {
        $this->useStore('database-test');
        $this->spyOnBumps();

        Article::create(['title' => 'Fourth']);
        Article::create(['title' => 'Fifth']);

        $this->assertSame(2, count(array_keys($this->bumps, 'queries.testing._memory_.rememberry_articles', true)));
    }
}
