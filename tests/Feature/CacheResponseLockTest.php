<?php

namespace Kalimulhaq\Rememberry\Tests\Feature;

use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Kalimulhaq\Rememberry\Tests\Fixtures\Stores\HookedLockStore;
use Kalimulhaq\Rememberry\Tests\TestCase;
use RuntimeException;

/**
 * Covers a cold route when two requests arrive together. One process cannot run two requests at once,
 * so the store runs code right before the lock is taken, the way a faster request would have.
 */
class CacheResponseLockTest extends TestCase
{
    private HookedLockStore $store;

    protected int $runs = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = new HookedLockStore;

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

    protected function defineRoutes($router): void
    {
        /** @var Router $router */
        $router->get('/page', function () {
            $this->runs++;

            return response('run '.$this->runs);
        })->middleware('rememberry.cache');

        $router->get('/nested', function () {
            $this->runs++;

            // A second request for the same page while this one still holds the lock.
            $this->get('/nested-inner');

            return response('outer '.$this->runs);
        })->middleware('rememberry.cache');

        $router->get('/nested-inner', fn () => response('inner'))->middleware('rememberry.cache');

        $router->get('/boom', function () {
            $this->runs++;

            throw new RuntimeException('boom');
        })->middleware('rememberry.cache');
    }

    public function test_a_request_that_waited_is_served_the_response_the_other_request_stored(): void
    {
        $this->store->beforeLock = function () {
            // The faster request runs the whole page and stores it.
            $this->get('/page');
        };

        $response = $this->get('/page');

        $response->assertContent('run 1');
        $this->assertSame(1, $this->runs, 'the waiting request did not run the controller');
    }

    public function test_a_waiter_that_times_out_runs_the_request_itself(): void
    {
        Sleep::fake();
        config()->set('rememberry.lock.wait', 0);

        // The outer request holds its own lock while its controller runs. A request for the same key cannot take it.
        $this->app['router']->get('/same', function () {
            $this->runs++;

            if ($this->runs === 1) {
                $this->get('/same')->assertContent('run 2');
            }

            return response('run '.$this->runs);
        })->middleware('rememberry.cache');

        $this->get('/same')->assertOk();

        $this->assertSame(2, $this->runs);
    }

    public function test_the_lock_is_released_when_the_controller_throws(): void
    {
        $this->get('/boom')->assertServerError();

        $this->assertNotEmpty($this->store->lockNames);

        foreach ($this->store->lockNames as $name) {
            $lock = $this->store->lock($name, 5);

            $this->assertTrue($lock->get(), "{$name} was left locked");
            $lock->release();
        }
    }

    public function test_the_lock_is_released_after_a_normal_response(): void
    {
        $this->get('/page');

        foreach ($this->store->lockNames as $name) {
            $lock = $this->store->lock($name, 5);

            $this->assertTrue($lock->get(), "{$name} was left locked");
            $lock->release();
        }
    }
}
