<?php

namespace Kalimulhaq\Rememberry\Tests\Feature;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Routing\Router;
use Kalimulhaq\Rememberry\Tests\TestCase;

/**
 * Covers `php artisan rememberry:clear`.
 */
class ClearCommandTest extends TestCase
{
    protected int $runs = 0;

    protected function defineRoutes($router): void
    {
        /** @var Router $router */
        $router->get('/page', function () {
            $this->runs++;

            return response('run '.$this->runs);
        })->middleware('rememberry.cache');

        $router->get('/reports', function () {
            $this->runs += 10;

            return response('run '.$this->runs);
        })->middleware('rememberry.cache:300,reports');
    }

    public function test_the_next_request_runs_the_controller_again(): void
    {
        $this->get('/page');
        $this->get('/page');
        $this->assertSame(1, $this->runs);

        $this->artisan('rememberry:clear')->assertSuccessful();

        $this->get('/page')->assertContent('run 2');
        $this->assertSame(2, $this->runs);
    }

    public function test_it_says_which_namespace_it_started(): void
    {
        $this->artisan('rememberry:clear')
            ->expectsOutputToContain('Started new entries for [responses]')
            ->assertSuccessful();
    }

    public function test_a_namespace_argument_clears_only_that_namespace(): void
    {
        $this->get('/page');
        $this->get('/reports');

        $this->artisan('rememberry:clear', ['namespace' => 'reports'])
            ->expectsOutputToContain('[reports]')
            ->assertSuccessful();

        $this->get('/page');
        $this->assertSame(11, $this->runs, 'the page entry is still there');

        $this->get('/reports');
        $this->assertSame(21, $this->runs, 'the reports entry started again');
    }

    public function test_without_an_argument_it_uses_the_configured_namespace(): void
    {
        config()->set('rememberry.responses.namespace', 'pages');

        $this->get('/page');

        $this->artisan('rememberry:clear')
            ->expectsOutputToContain('[pages]')
            ->assertSuccessful();

        $this->get('/page');

        $this->assertSame(2, $this->runs);
    }

    public function test_the_command_is_registered(): void
    {
        $this->assertArrayHasKey('rememberry:clear', $this->app[Kernel::class]->all());
    }
}
