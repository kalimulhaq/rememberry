<?php

namespace Kalimulhaq\Rememberry\Tests\Feature;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Kalimulhaq\Rememberry\Support\Facades\Rememberry;
use Kalimulhaq\Rememberry\Tests\Fixtures\Stores\HookedLockStore;
use Kalimulhaq\Rememberry\Tests\Fixtures\Stores\LocklessStore;
use Kalimulhaq\Rememberry\Tests\TestCase;
use RuntimeException;

/**
 * Covers the single computation of a cold key.
 *
 * One process cannot run two requests at once, so the store runs code right before the lock
 * is taken, the way another request that was faster would have.
 */
class ColdKeyLockTest extends TestCase
{
    private HookedLockStore $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = new HookedLockStore;

        // `Cache::extend` binds the closure to the cache manager, so the store comes in through `use`.
        $store = $this->store;
        Cache::extend('hooked', fn () => Cache::repository($store));
        config()->set('cache.stores.hooked', ['driver' => 'hooked']);
        $this->useStore('hooked');
    }

    protected function tearDown(): void
    {
        Sleep::fake(false);

        parent::tearDown();
    }

    public function test_a_waiter_uses_the_value_stored_while_it_waited(): void
    {
        $ran = false;

        // The other request finishes first and stores its value.
        $this->store->beforeLock = fn () => Rememberry::remember('stats.customers', [], fn () => 'from-the-other-request');

        $result = Rememberry::remember('stats.customers', [], function () use (&$ran) {
            $ran = true;

            return 'mine';
        });

        $this->assertSame('from-the-other-request', $result);
        $this->assertFalse($ran, 'the waiter did not compute again');
    }

    public function test_cold_key_runs_the_callback_once_for_calls_after_it(): void
    {
        $calls = 0;
        $callback = function () use (&$calls) {
            $calls++;

            return 'value';
        };

        Rememberry::remember('stats.customers', [], $callback);
        Rememberry::remember('stats.customers', [], $callback);
        Rememberry::remember('stats.customers', [], $callback);

        $this->assertSame(1, $calls);
    }

    public function test_a_waiter_that_times_out_computes_the_value_itself(): void
    {
        Sleep::fake();
        config()->set('rememberry.lock.wait', 0);

        // The outer call holds the lock while its callback runs, so the inner call cannot take it.
        $result = Rememberry::remember('stats.customers', [], function () {
            $inner = Rememberry::remember('stats.customers', [], fn () => 'inner');

            return 'outer after '.$inner;
        });

        $this->assertSame('outer after inner', $result);
    }

    public function test_lock_is_released_after_the_call(): void
    {
        Rememberry::remember('stats.customers', [], fn () => 'x');

        $this->assertNotEmpty($this->store->lockNames);

        foreach ($this->store->lockNames as $name) {
            $lock = $this->store->lock($name, 5);

            $this->assertTrue($lock->get(), "{$name} was left locked");
            $lock->release();
        }
    }

    public function test_lock_is_released_when_the_callback_throws(): void
    {
        try {
            Rememberry::remember('stats.customers', [], fn () => throw new RuntimeException('boom'));
        } catch (RuntimeException) {
        }

        $lock = $this->store->lock($this->store->lockNames[0], 5);

        $this->assertTrue($lock->get());
    }

    public function test_a_lock_timeout_thrown_by_the_callback_is_not_taken_for_the_waiting_timeout(): void
    {
        $calls = 0;

        try {
            Rememberry::remember('stats.customers', [], function () use (&$calls) {
                $calls++;

                throw new LockTimeoutException('the callback own lock timed out');
            });

            $this->fail('the exception of the callback must come out');
        } catch (LockTimeoutException $e) {
            $this->assertSame('the callback own lock timed out', $e->getMessage());
        }

        $this->assertSame(1, $calls, 'the callback ran once, not again without the lock');
    }

    public function test_lock_is_released_when_the_callback_throws_a_lock_timeout(): void
    {
        try {
            Rememberry::remember('stats.customers', [], fn () => throw new LockTimeoutException);
        } catch (LockTimeoutException) {
        }

        $lock = $this->store->lock($this->store->lockNames[0], 5);

        $this->assertTrue($lock->get());
    }

    public function test_lock_name_starts_with_the_prefix(): void
    {
        Rememberry::remember('stats.customers', [], fn () => 'x');

        $this->assertStringStartsWith('rememberry:lock:rememberry:stats.customers:', $this->store->lockNames[0]);
    }

    public function test_lock_hold_time_comes_from_the_config(): void
    {
        config()->set('rememberry.lock.hold', 33);

        Rememberry::remember('stats.customers', [], fn () => 'x');

        $this->assertSame([33], $this->store->lockSeconds);
    }

    public function test_warm_key_does_not_take_the_lock(): void
    {
        Rememberry::remember('stats.customers', [], fn () => 'x');
        $locks = count($this->store->lockNames);

        Rememberry::remember('stats.customers', [], fn () => 'x');

        $this->assertSame($locks, count($this->store->lockNames));
    }

    public function test_store_without_locks_still_remembers_the_value(): void
    {
        Cache::extend('lockless', fn () => Cache::repository(new LocklessStore));
        config()->set('cache.stores.lockless', ['driver' => 'lockless']);
        $this->useStore('lockless');
        $calls = 0;
        $callback = function () use (&$calls) {
            $calls++;

            return 'value';
        };

        Rememberry::remember('stats.customers', [], $callback);
        $result = Rememberry::remember('stats.customers', [], $callback);

        $this->assertSame('value', $result);
        $this->assertSame(1, $calls);
    }
}
