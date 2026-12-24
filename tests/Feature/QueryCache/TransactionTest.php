<?php

namespace Kalimulhaq\Rememberry\Tests\Feature\QueryCache;

use Illuminate\Support\Facades\DB;
use Kalimulhaq\Rememberry\Tests\Fixtures\Models\Article;
use Kalimulhaq\Rememberry\Tests\Fixtures\Models\Author;
use RuntimeException;

/**
 * Covers writes inside a transaction: new entries start after the commit, once, and never on a
 * rollback. Reads inside a transaction are never cached.
 */
class TransactionTest extends QueryCacheCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->seedArticles();
        $this->spyOnBumps();
    }

    private function titles(): int
    {
        return Article::query()->cached()->count();
    }

    // ── writes ───────────────────────────────────────────────────────────────

    public function test_a_write_outside_a_transaction_starts_new_entries_at_once(): void
    {
        Article::create(['title' => 'Fourth']);

        $this->assertSame(1, $this->bumpsOf('articles'));
    }

    public function test_a_commit_starts_new_entries_and_only_after_the_commit(): void
    {
        $this->titles();
        $version = $this->tableVersion('articles');

        DB::beginTransaction();
        Article::create(['title' => 'Fourth']);

        $this->assertSame(0, $this->bumpsOf('articles'), 'nothing is bumped before the commit');
        $this->assertSame($version, $this->tableVersion('articles'));

        DB::commit();

        $this->assertSame(1, $this->bumpsOf('articles'));
        $this->assertNotSame($version, $this->tableVersion('articles'));
        $this->assertSame(4, $this->titles());
    }

    public function test_many_writes_to_one_table_in_a_transaction_bump_it_once(): void
    {
        DB::transaction(function () {
            Article::create(['title' => 'A']);
            Article::create(['title' => 'B']);
            Article::query()->where('title', 'A')->update(['views' => 1]);
            DB::table('articles')->where('title', 'B')->delete();
        });

        $this->assertSame(1, $this->bumpsOf('articles'));
    }

    public function test_each_table_written_in_a_transaction_is_bumped(): void
    {
        DB::transaction(function () {
            Article::create(['title' => 'A']);
            Author::create(['name' => 'Cy']);
        });

        $this->assertSame(1, $this->bumpsOf('articles'));
        $this->assertSame(1, $this->bumpsOf('authors'));
    }

    public function test_a_rollback_bumps_nothing_and_keeps_the_entry(): void
    {
        $this->titles();
        $this->bumps = [];
        $this->forgetSql();

        try {
            DB::transaction(function () {
                Article::create(['title' => 'Fourth']);

                throw new RuntimeException('stop');
            });
        } catch (RuntimeException) {
            //
        }

        $this->assertSame(0, $this->bumpsOf('articles'));
        $this->forgetSql();
        $this->assertSame(3, $this->titles());
        $this->assertSame(0, $this->totalReads(), 'the old entry is still served');
    }

    public function test_a_rolled_back_transaction_does_not_stop_the_next_one_from_bumping(): void
    {
        try {
            DB::transaction(function () {
                Article::create(['title' => 'Fourth']);

                throw new RuntimeException('stop');
            });
        } catch (RuntimeException) {
            //
        }

        DB::transaction(fn () => Article::create(['title' => 'Fifth']));

        $this->assertSame(1, $this->bumpsOf('articles'));
        $this->assertSame(4, $this->titles());
    }

    public function test_a_rolled_back_savepoint_inside_a_committed_transaction(): void
    {
        DB::transaction(function () {
            Article::create(['title' => 'Kept']);

            try {
                DB::transaction(function () {
                    Article::create(['title' => 'Dropped']);

                    throw new RuntimeException('stop');
                });
            } catch (RuntimeException) {
                //
            }
        });

        $this->assertGreaterThanOrEqual(1, $this->bumpsOf('articles'));
        $this->assertSame(4, $this->titles());
    }

    public function test_a_write_made_after_a_rolled_back_savepoint_is_still_bumped(): void
    {
        $this->titles();

        DB::transaction(function () {
            try {
                DB::transaction(function () {
                    Article::create(['title' => 'Dropped']);

                    throw new RuntimeException('stop');
                });
            } catch (RuntimeException) {
                //
            }

            Article::create(['title' => 'Kept']);
        });

        $this->assertGreaterThanOrEqual(1, $this->bumpsOf('articles'));
        $this->assertSame(4, $this->titles());
    }

    // ── reads ────────────────────────────────────────────────────────────────

    public function test_a_read_inside_a_transaction_reads_the_database_even_when_an_entry_exists(): void
    {
        $this->titles();
        $this->forgetSql();

        DB::transaction(function () {
            $this->titles();
            $this->titles();
        });

        $this->assertSame(2, $this->totalReads());
    }

    public function test_a_read_inside_a_transaction_sees_its_own_uncommitted_write(): void
    {
        $this->titles();

        DB::transaction(function () {
            Article::create(['title' => 'Fourth']);

            $this->assertSame(4, $this->titles());
        });
    }

    public function test_a_read_inside_a_transaction_stores_nothing(): void
    {
        DB::transaction(function () {
            $this->titles();
        });
        $this->forgetSql();

        $this->titles();
        $this->titles();

        $this->assertSame(1, $this->totalReads());
    }

    public function test_a_read_after_the_commit_is_cached_again(): void
    {
        DB::transaction(fn () => Article::create(['title' => 'Fourth']));
        $this->forgetSql();

        $this->titles();
        $this->titles();

        $this->assertSame(1, $this->totalReads());
    }

    // ── no transaction manager ───────────────────────────────────────────────

    public function test_a_connection_without_a_transaction_manager_bumps_at_once(): void
    {
        $connection = DB::connection();
        $manager = (new \ReflectionProperty($connection, 'transactionsManager'));
        $previous = $manager->getValue($connection);
        $manager->setValue($connection, null);

        try {
            DB::transaction(fn () => Article::create(['title' => 'Fourth']));
        } finally {
            $manager->setValue($connection, $previous);
        }

        $this->assertSame(1, $this->bumpsOf('articles'));
    }
}
