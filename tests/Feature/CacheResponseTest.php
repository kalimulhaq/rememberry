<?php

namespace Kalimulhaq\Rememberry\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Router;
use InvalidArgumentException;
use Kalimulhaq\Rememberry\Http\Middleware\CacheResponse;
use Kalimulhaq\Rememberry\Rememberry;
use Kalimulhaq\Rememberry\Support\Facades\Rememberry as RememberryFacade;
use Kalimulhaq\Rememberry\Tests\Fixtures\Profiles\AllowAnyMethodProfile;
use Kalimulhaq\Rememberry\Tests\Fixtures\Profiles\NeverStoreProfile;
use Kalimulhaq\Rememberry\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

/**
 * Covers the `rememberry.cache` route middleware: what is stored, what is refused, and what makes a new entry.
 */
class CacheResponseTest extends TestCase
{
    /**
     * How many times each route's controller ran.
     *
     * @var array<string, int>
     */
    protected array $runs = [];

    /**
     * Counts a run of a controller and returns the count.
     */
    protected function ran(string $route): int
    {
        return $this->runs[$route] = ($this->runs[$route] ?? 0) + 1;
    }

    protected function defineRoutes($router): void
    {
        /** @var Router $router */
        $router->get('/page', fn () => response('run '.$this->ran('page'), 201, [
            'Content-Type' => 'text/plain',
            'Content-Language' => 'en',
            'X-Custom' => 'kept-only-when-live',
        ]))->middleware('rememberry.cache');

        $router->get('/public', fn () => response('run '.$this->ran('public'), 200, ['Cache-Control' => 'public, max-age=60']))
            ->middleware('rememberry.cache');

        $router->post('/override', fn () => response('run '.$this->ran('override').' x='.request()->input('x')));
        $router->get('/override', fn () => response('run '.$this->ran('override').' x='.request()->input('x')))
            ->middleware('rememberry.cache');

        $router->get('/secure', fn () => response('run '.$this->ran('secure'), 200, [
            'Content-Security-Policy' => "default-src 'self'",
            'X-Frame-Options' => 'DENY',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'Content-Disposition' => 'attachment; filename="report.html"',
        ]))->middleware('rememberry.cache');

        $router->get('/json', fn () => new JsonResponse(['run' => $this->ran('json')]))->middleware('rememberry.cache');

        $router->get('/whoami', fn () => response('user '.auth()->id().' run '.$this->ran('whoami')))
            ->middleware('rememberry.cache');

        $router->get('/shared', fn () => response('user '.auth()->id().' run '.$this->ran('shared')))
            ->middleware('rememberry.cache:,,shared');

        $router->get('/reports', fn () => response('run '.$this->ran('reports')))
            ->middleware('rememberry.cache:300,reports');

        $router->get('/short', fn () => response('run '.$this->ran('short')))
            ->middleware('rememberry.cache:10');

        $router->post('/submit', fn () => response('run '.$this->ran('submit')))->middleware('rememberry.cache');

        $router->get('/missing', fn () => response('run '.$this->ran('missing'), 404))->middleware('rememberry.cache');
        $router->get('/moved', fn () => redirect('/page'))->middleware('rememberry.cache');
        $router->get('/cookie', fn () => response('run '.$this->ran('cookie'))->withCookie(new Cookie('seen', '1')))
            ->middleware('rememberry.cache');
        $router->get('/stream', function () {
            $this->ran('stream');

            return response()->stream(fn () => print 'streamed');
        })->middleware('rememberry.cache');
        $router->get('/file', function () {
            $this->ran('file');

            return response()->file(__FILE__);
        })->middleware('rememberry.cache');
        $router->get('/no-store', fn () => response('run '.$this->ran('no-store'), 200, ['Cache-Control' => 'no-store']))
            ->middleware('rememberry.cache');
        $router->get('/private', fn () => response('run '.$this->ran('private'), 200, ['Cache-Control' => 'private']))
            ->middleware('rememberry.cache');
        $router->get('/big', fn () => response(str_repeat('x', 100).$this->ran('big')))->middleware('rememberry.cache');
        $router->get('/binary', fn () => response("\xff\x00\xfe".$this->ran('binary'), 200, ['Content-Type' => 'application/octet-stream']))
            ->middleware('rememberry.cache');
        $router->get('/boom', fn () => throw new \RuntimeException('boom'.$this->ran('boom')))->middleware('rememberry.cache');

        $router->get('/by-using', fn () => response('run '.$this->ran('by-using')))
            ->middleware(CacheResponse::using(fresh: 300, namespace: 'reports'));

        $router->get('/bad-fresh', fn () => response('x'))->middleware('rememberry.cache:soon');
        $router->get('/bad-shared', fn () => response('x'))->middleware('rememberry.cache:300,reports,everyone');
    }

    // ── hit and miss ─────────────────────────────────────────────────────────

    #[DataProvider('stores')]
    public function test_the_second_request_is_served_from_the_cache(string $store): void
    {
        $this->useStore($store);

        $this->get('/page')->assertSee('run 1');
        $this->get('/page')->assertSee('run 1');

        $this->assertSame(1, $this->runs['page']);
    }

    public function test_a_hit_keeps_the_status_the_body_and_the_whitelisted_headers(): void
    {
        $miss = $this->get('/page');
        $hit = $this->get('/page');

        $hit->assertStatus(201);
        $hit->assertContent('run 1');
        // The charset suffix differs between Symfony versions, so compare with what the live response sent.
        $hit->assertHeader('Content-Type', $miss->headers->get('Content-Type'));
        $hit->assertHeader('Content-Language', 'en');
        $this->assertStringStartsWith('text/plain', (string) $hit->headers->get('Content-Type'));
    }

    public function test_the_cache_control_of_the_app_is_kept_on_a_hit(): void
    {
        $miss = $this->get('/public');
        $hit = $this->get('/public');

        $this->assertSame(1, $this->runs['public']);
        $this->assertSame($miss->headers->get('Cache-Control'), $hit->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=60', (string) $hit->headers->get('Cache-Control'));
    }

    public function test_the_security_headers_of_the_app_are_kept_on_a_hit(): void
    {
        $miss = $this->get('/secure');
        $hit = $this->get('/secure');

        $this->assertSame(1, $this->runs['secure']);

        foreach (['Content-Security-Policy', 'X-Frame-Options', 'X-Content-Type-Options', 'Referrer-Policy', 'Content-Disposition'] as $name) {
            $this->assertNotNull($miss->headers->get($name), "{$name} is on the live response");
            $this->assertSame($miss->headers->get($name), $hit->headers->get($name), "{$name} is on the hit");
        }
    }

    public function test_the_config_default_of_the_kept_headers_matches_the_middleware_default(): void
    {
        $this->assertSame(CacheResponse::HEADERS, config('rememberry.responses.headers'));
    }

    public function test_a_header_outside_the_whitelist_is_dropped_on_a_hit(): void
    {
        $miss = $this->get('/page');
        $hit = $this->get('/page');

        $miss->assertHeader('X-Custom', 'kept-only-when-live');
        $hit->assertHeaderMissing('X-Custom');
    }

    public function test_a_json_response_comes_back_as_json(): void
    {
        $this->get('/json');
        $hit = $this->get('/json');

        $hit->assertJson(['run' => 1]);
        $hit->assertHeader('Content-Type', 'application/json');
        $this->assertSame(1, $this->runs['json']);
    }

    public function test_a_body_that_is_not_utf_8_survives_a_round_trip_on_every_store(): void
    {
        foreach (self::stores() as [$store]) {
            $this->runs = [];
            $this->useStore($store);
            RememberryFacade::bump('responses');

            $this->get('/binary');
            $hit = $this->get('/binary');

            $this->assertSame("\xff\x00\xfe1", $hit->getContent(), $store);
            $this->assertSame(1, $this->runs['binary'], $store);
        }
    }

    // ── what makes a different entry ─────────────────────────────────────────

    public function test_the_order_of_the_query_does_not_make_a_new_entry(): void
    {
        $this->get('/page?a=1&b=2');
        $this->get('/page?b=2&a=1');

        $this->assertSame(1, $this->runs['page']);
    }

    public function test_another_query_is_another_entry(): void
    {
        $this->get('/page?a=1');
        $this->get('/page?a=2');

        $this->assertSame(2, $this->runs['page']);
    }

    public function test_a_query_and_no_query_are_different_entries(): void
    {
        $this->get('/page');
        $this->get('/page?a=1');

        $this->assertSame(2, $this->runs['page']);
    }

    public function test_another_path_is_another_entry(): void
    {
        $this->get('/page');
        $this->get('/json');

        $this->assertSame(1, $this->runs['page']);
        $this->assertSame(1, $this->runs['json']);
    }

    public function test_another_host_is_another_entry(): void
    {
        $this->get('http://one.test/page');
        $this->get('http://two.test/page');
        $this->get('http://one.test/page');

        $this->assertSame(2, $this->runs['page']);
    }

    public function test_head_and_get_are_different_entries(): void
    {
        $this->get('/page');
        $this->call('HEAD', '/page');

        $this->assertSame(2, $this->runs['page']);
    }

    public function test_asking_for_json_is_another_entry_than_asking_for_html(): void
    {
        $this->get('/page')->assertSee('run 1');
        // Not `getJson()`: that helper sends a body (`[]`) with the GET, which the default profile refuses.
        $this->get('/page', ['Accept' => 'application/json'])->assertSee('run 2');
        $this->get('/page', ['Accept' => 'application/json'])->assertSee('run 2');

        $this->assertSame(2, $this->runs['page']);
    }

    public function test_a_configured_vary_header_makes_an_entry_per_value(): void
    {
        config()->set('rememberry.responses.vary', ['Accept-Language']);

        $this->get('/page', ['Accept-Language' => 'en']);
        $this->get('/page', ['Accept-Language' => 'fr']);
        $this->get('/page', ['Accept-Language' => 'en']);

        $this->assertSame(2, $this->runs['page']);
    }

    public function test_a_header_that_is_not_configured_to_vary_does_not_make_a_new_entry(): void
    {
        $this->get('/page', ['Accept-Language' => 'en']);
        $this->get('/page', ['Accept-Language' => 'fr']);

        $this->assertSame(1, $this->runs['page']);
    }

    public function test_the_vary_header_name_is_read_in_any_case(): void
    {
        config()->set('rememberry.responses.vary', ['accept-language']);

        $this->get('/page', ['Accept-Language' => 'en']);
        $this->get('/page', ['Accept-Language' => 'fr']);

        $this->assertSame(2, $this->runs['page']);
    }

    // ── who the entry belongs to ─────────────────────────────────────────────

    public function test_each_user_has_their_own_entry(): void
    {
        $this->actingAs(new GenericUser(['id' => 1]));
        $one = $this->get('/whoami');
        $this->actingAs(new GenericUser(['id' => 2]));
        $two = $this->get('/whoami');
        $this->actingAs(new GenericUser(['id' => 1]));
        $oneAgain = $this->get('/whoami');

        $one->assertContent('user 1 run 1');
        $two->assertContent('user 2 run 2');
        $oneAgain->assertContent('user 1 run 1');
    }

    public function test_a_guest_does_not_get_the_page_of_a_user(): void
    {
        $this->actingAs(new GenericUser(['id' => 1]));
        $this->get('/whoami');
        $this->app['auth']->forgetGuards();

        $this->get('/whoami')->assertContent('user  run 2');
    }

    public function test_a_shared_route_gives_every_user_the_same_entry(): void
    {
        $this->actingAs(new GenericUser(['id' => 1]));
        $this->get('/shared');
        $this->actingAs(new GenericUser(['id' => 2]));
        $second = $this->get('/shared');

        $second->assertContent('user 1 run 1');
        $this->assertSame(1, $this->runs['shared']);
    }

    // ── what is refused ──────────────────────────────────────────────────────

    public function test_a_post_request_is_never_cached(): void
    {
        $this->post('/submit');
        $this->post('/submit');

        $this->assertSame(2, $this->runs['submit']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function refusedResponses(): array
    {
        return [
            'not found' => ['/missing'],
            'cookie' => ['/cookie'],
            'no-store' => ['/no-store'],
            'private' => ['/private'],
        ];
    }

    #[DataProvider('refusedResponses')]
    public function test_a_response_the_profile_refuses_runs_the_controller_every_time(string $uri): void
    {
        $route = ltrim($uri, '/');

        $this->get($uri);
        $this->get($uri);

        $this->assertSame(2, $this->runs[$route]);
    }

    public function test_a_refused_response_reaches_the_client_unchanged(): void
    {
        $this->get('/missing')->assertNotFound()->assertContent('run 1');
        $this->get('/cookie')->assertCookie('seen', '1', false);
    }

    public function test_a_redirect_is_not_cached(): void
    {
        $this->get('/moved')->assertRedirect('/page');
        $this->get('/moved')->assertRedirect('/page');

        $this->assertArrayNotHasKey('page', $this->runs);
    }

    public function test_a_streamed_response_is_not_cached(): void
    {
        $this->get('/stream')->assertOk();
        $this->get('/stream')->assertOk();

        $this->assertSame(2, $this->runs['stream']);
    }

    public function test_a_file_response_is_not_cached(): void
    {
        $this->get('/file')->assertOk();
        $this->get('/file')->assertOk();

        $this->assertSame(2, $this->runs['file']);
    }

    public function test_a_body_over_max_bytes_is_returned_but_not_stored(): void
    {
        config()->set('rememberry.responses.max_bytes', 50);

        $this->get('/big')->assertSee('x');
        $this->get('/big')->assertSee('x');

        $this->assertSame(2, $this->runs['big']);
    }

    public function test_a_body_inside_max_bytes_is_stored(): void
    {
        config()->set('rememberry.responses.max_bytes', 500);

        $this->get('/big');
        $this->get('/big');

        $this->assertSame(1, $this->runs['big']);
    }

    public function test_a_get_request_with_a_json_body_is_not_cached(): void
    {
        $this->call('GET', '/page', server: ['CONTENT_TYPE' => 'application/json'], content: '{"a":1}');
        $this->call('GET', '/page', server: ['CONTENT_TYPE' => 'application/json'], content: '{"a":2}');

        $this->assertSame(2, $this->runs['page']);
    }

    public function test_a_post_overridden_to_get_is_never_cached(): void
    {
        // Laravel turns this on in `Request::capture()`. It is global state, so it is switched off again.
        $property = new ReflectionProperty(SymfonyRequest::class, 'httpMethodParameterOverride');
        $property->setValue(null, true);

        try {
            $this->call('POST', '/override', ['_method' => 'GET', 'x' => 'ATTACKER'])->assertSee('x=ATTACKER');
            $plain = $this->get('/override');
        } finally {
            $property->setValue(null, false);
        }

        $plain->assertContent('run 2 x=');
        $this->assertSame(2, $this->runs['override']);
    }

    public function test_a_request_with_credentials_and_no_user_is_not_cached(): void
    {
        $this->get('/page', ['Authorization' => 'Bearer token']);
        $this->get('/page', ['Authorization' => 'Bearer token']);

        $this->assertSame(2, $this->runs['page']);
    }

    public function test_a_request_with_credentials_and_a_user_is_cached(): void
    {
        $this->actingAs(new GenericUser(['id' => 1]));

        $this->get('/page', ['Authorization' => 'Bearer token']);
        $this->get('/page', ['Authorization' => 'Bearer token']);

        $this->assertSame(1, $this->runs['page']);
    }

    public function test_an_exception_of_the_controller_is_not_cached(): void
    {
        $this->get('/boom')->assertServerError();
        $this->get('/boom')->assertServerError();

        $this->assertSame(2, $this->runs['boom']);
    }

    // ── windows ──────────────────────────────────────────────────────────────

    public function test_the_default_window_is_the_fresh_default_and_there_is_no_refresh_after_it(): void
    {
        $this->get('/page');

        $this->travelSeconds(59);
        $this->get('/page');
        $this->assertSame(1, $this->runs['page']);

        $this->travelSeconds(2);
        $this->get('/page')->assertContent('run 2');
        $this->runDeferred();

        $this->assertSame(2, $this->runs['page'], 'nothing ran again after the response');
    }

    public function test_a_route_sets_its_own_fresh_seconds(): void
    {
        $this->get('/short');

        $this->travelSeconds(9);
        $this->get('/short');
        $this->assertSame(1, $this->runs['short']);

        $this->travelSeconds(2);
        $this->get('/short');
        $this->assertSame(2, $this->runs['short']);
    }

    public function test_the_config_fresh_is_used_when_the_route_sets_none(): void
    {
        config()->set('rememberry.responses.fresh', 5);

        $this->get('/page');
        $this->travelSeconds(6);
        $this->get('/page');

        $this->assertSame(2, $this->runs['page']);
    }

    public function test_the_fresh_seconds_of_the_route_win_over_the_config(): void
    {
        config()->set('rememberry.responses.fresh', 1);

        $this->get('/short');
        $this->travelSeconds(5);
        $this->get('/short');

        $this->assertSame(1, $this->runs['short']);
    }

    public function test_using_builds_a_working_route_middleware(): void
    {
        $this->get('/by-using');
        $this->travelSeconds(200);
        $this->get('/by-using');

        $this->assertSame(1, $this->runs['by-using']);

        RememberryFacade::bump('reports');
        $this->get('/by-using');

        $this->assertSame(2, $this->runs['by-using'], 'it uses the reports namespace');
    }

    // ── namespaces and bump ──────────────────────────────────────────────────

    public function test_bumping_the_default_namespace_starts_new_entries(): void
    {
        $this->get('/page');
        RememberryFacade::bump('responses');
        $this->get('/page');

        $this->assertSame(2, $this->runs['page']);
    }

    public function test_bumping_another_namespace_leaves_the_entry_alone(): void
    {
        $this->get('/page');
        RememberryFacade::bump('reports');
        $this->get('/page');

        $this->assertSame(1, $this->runs['page']);
    }

    public function test_a_route_with_its_own_namespace_is_bumped_by_that_namespace(): void
    {
        $this->get('/reports');
        RememberryFacade::bump('reports');
        $this->get('/reports');

        $this->assertSame(2, $this->runs['reports']);
    }

    public function test_the_configured_namespace_is_the_default(): void
    {
        config()->set('rememberry.responses.namespace', 'pages');

        $this->get('/page');
        RememberryFacade::bump('responses');
        $this->get('/page');
        $this->assertSame(1, $this->runs['page']);

        RememberryFacade::bump('pages');
        $this->get('/page');
        $this->assertSame(2, $this->runs['page']);
    }

    // ── parameters ───────────────────────────────────────────────────────────

    public function test_a_fresh_window_that_is_not_a_number_throws(): void
    {
        $this->withoutExceptionHandling();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('[soon]');

        $this->get('/bad-fresh');
    }

    public function test_a_third_parameter_other_than_shared_throws(): void
    {
        $this->withoutExceptionHandling();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('[everyone]');

        $this->get('/bad-shared');
    }

    // ── switches ─────────────────────────────────────────────────────────────

    public function test_nothing_is_stored_while_the_kill_switch_is_off(): void
    {
        config()->set('rememberry.enabled', false);

        $this->get('/page')->assertSee('run 1');
        $this->get('/page')->assertSee('run 2');
        $this->assertSame(2, $this->runs['page']);

        config()->set('rememberry.enabled', true);
        $this->get('/page')->assertSee('run 3');
        $this->get('/page')->assertSee('run 3');
    }

    public function test_a_response_that_is_not_stored_is_not_remembered_as_null_when_cache_null_is_on(): void
    {
        config()->set('rememberry.cache_null', true);

        $this->get('/missing')->assertNotFound()->assertContent('run 1');
        $this->get('/missing')->assertNotFound()->assertContent('run 2');

        $this->assertSame(2, $this->runs['missing']);
    }

    public function test_cached_responses_still_hit_when_cache_null_is_on(): void
    {
        config()->set('rememberry.cache_null', true);

        $this->get('/page');
        $this->get('/page')->assertContent('run 1');

        $this->assertSame(1, $this->runs['page']);
    }

    public function test_the_hit_header_says_miss_then_hit(): void
    {
        config()->set('rememberry.responses.hit_header', 'X-Rememberry');

        $this->get('/page')->assertHeader('X-Rememberry', 'miss');
        $this->get('/page')->assertHeader('X-Rememberry', 'hit');
    }

    public function test_there_is_no_hit_header_by_default(): void
    {
        $this->get('/page')->assertHeaderMissing('X-Rememberry');
        $this->get('/page')->assertHeaderMissing('X-Rememberry');
    }

    // ── profile ──────────────────────────────────────────────────────────────

    public function test_a_profile_that_never_stores_makes_every_request_run(): void
    {
        config()->set('rememberry.responses.profile', NeverStoreProfile::class);

        $this->get('/page');
        $this->get('/page');

        $this->assertSame(2, $this->runs['page']);
    }

    public function test_a_profile_can_allow_other_methods(): void
    {
        config()->set('rememberry.responses.profile', AllowAnyMethodProfile::class);

        $this->post('/submit')->assertSee('run 1');
        $this->post('/submit')->assertSee('run 1');

        $this->assertSame(1, $this->runs['submit']);
    }

    // ── guards ───────────────────────────────────────────────────────────────

    public function test_a_late_call_of_the_callback_does_not_run_the_request_again(): void
    {
        $spy = new class($this->app->make(CacheFactory::class), $this->app->make(Config::class), $this->app) extends Rememberry
        {
            public ?\Closure $captured = null;

            public function __construct(CacheFactory $cache, Config $config, Container $container)
            {
                parent::__construct($cache, $config, $container);
            }

            public function remember(string $namespace, array $parts, \Closure $callback, bool $shared = false, ?int $fresh = null, ?int $stale = null, ?bool $cacheNull = null): mixed
            {
                $this->captured = $callback;

                return parent::remember($namespace, $parts, $callback, $shared, $fresh, $stale, $cacheNull);
            }
        };

        $this->app->instance(Rememberry::class, $spy);

        $this->get('/page');
        $this->assertNotNull($spy->captured);

        // A refresh after the response would call the callback again. It must neither run the request nor store anything.
        $this->assertNull(($spy->captured)());
        $this->assertSame(1, $this->runs['page']);
    }

    public function test_the_aliases_are_registered_on_the_router(): void
    {
        $middleware = $this->app['router']->getMiddleware();

        $this->assertSame(CacheResponse::class, $middleware['rememberry.cache']);
        $this->assertArrayHasKey('rememberry.nocache', $middleware);
    }
}
