<?php

namespace Kalimulhaq\Rememberry\Tests\Feature;

use Illuminate\Routing\Router;
use Kalimulhaq\Rememberry\Tests\TestCase;

/**
 * Covers routes in the `web` group, where a page can hold the CSRF token of the visitor's session.
 */
class CacheResponseSessionTest extends TestCase
{
    protected int $runs = 0;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
    }

    protected function defineRoutes($router): void
    {
        /** @var Router $router */
        $router->middleware(['web', 'rememberry.cache'])->group(function (Router $router) {
            $router->get('/form', function () {
                $this->runs++;

                return response('run '.$this->runs.' token '.csrf_token());
            });

            $router->get('/plain', function () {
                $this->runs++;

                return response('run '.$this->runs);
            });
        });
    }

    public function test_a_page_with_the_session_token_is_not_shared_with_the_next_visitor(): void
    {
        $first = $this->get('/form');
        $second = $this->get('/form');

        $this->assertSame(2, $this->runs);
        $this->assertNotSame($first->getContent(), $second->getContent(), 'each visitor has their own token');
    }

    public function test_a_page_without_the_token_is_still_cached_in_the_web_group(): void
    {
        $this->get('/plain');
        $this->get('/plain');

        $this->assertSame(1, $this->runs);
    }
}
