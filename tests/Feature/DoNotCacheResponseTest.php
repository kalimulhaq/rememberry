<?php

namespace Kalimulhaq\Rememberry\Tests\Feature;

use Illuminate\Routing\Router;
use Kalimulhaq\Rememberry\Http\Middleware\CacheResponse;
use Kalimulhaq\Rememberry\Tests\TestCase;

/**
 * Covers `rememberry.nocache`, which keeps one route of a cached group out of the cache.
 */
class DoNotCacheResponseTest extends TestCase
{
    /**
     * @var array<string, int>
     */
    protected array $runs = [];

    protected function ran(string $route): int
    {
        return $this->runs[$route] = ($this->runs[$route] ?? 0) + 1;
    }

    protected function defineRoutes($router): void
    {
        /** @var Router $router */
        $router->middleware('rememberry.cache')->group(function (Router $router) {
            $router->get('/cached', fn () => response('run '.$this->ran('cached')));

            // The no-cache middleware sits inside the group, so it runs after the cache middleware.
            $router->get('/inner', fn () => response('run '.$this->ran('inner')))->middleware('rememberry.nocache');
        });

        // Listed before the cache middleware, so it runs first.
        $router->get('/outer', fn () => response('run '.$this->ran('outer')))
            ->middleware(['rememberry.nocache', 'rememberry.cache']);

        $router->get('/parameterized', fn () => response('run '.$this->ran('parameterized')))
            ->middleware('rememberry.cache:300,reports')
            ->withoutMiddleware('rememberry.cache');

        $router->get('/exact', fn () => response('run '.$this->ran('exact')))
            ->middleware(CacheResponse::using(fresh: 300, namespace: 'reports'))
            ->withoutMiddleware(CacheResponse::using(fresh: 300, namespace: 'reports'));
    }

    public function test_the_other_routes_of_the_group_are_cached(): void
    {
        $this->get('/cached');
        $this->get('/cached');

        $this->assertSame(1, $this->runs['cached']);
    }

    public function test_a_route_with_nocache_inside_the_group_runs_every_time(): void
    {
        $this->get('/inner')->assertSee('run 1');
        $this->get('/inner')->assertSee('run 2');
    }

    public function test_nocache_listed_before_the_cache_middleware_also_runs_every_time(): void
    {
        $this->get('/outer')->assertSee('run 1');
        $this->get('/outer')->assertSee('run 2');
    }

    public function test_nocache_does_not_store_for_a_later_request(): void
    {
        $this->get('/inner');
        $this->get('/inner');
        $this->get('/inner')->assertSee('run 3');
    }

    public function test_without_middleware_by_alias_does_not_remove_a_middleware_with_parameters(): void
    {
        // Laravel removes a middleware only when the whole string matches, parameters included.
        $this->get('/parameterized');
        $this->get('/parameterized');

        $this->assertSame(1, $this->runs['parameterized'], 'the cache is still on, use rememberry.nocache instead');
    }

    public function test_without_middleware_with_the_exact_string_removes_it(): void
    {
        $this->get('/exact');
        $this->get('/exact');

        $this->assertSame(2, $this->runs['exact']);
    }
}
