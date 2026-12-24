<?php

namespace Kalimulhaq\Rememberry\Tests\Unit\Support;

use Illuminate\Config\Repository;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Kalimulhaq\Rememberry\Support\DefaultResponseProfile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DefaultResponseProfileTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $responses  The `rememberry.responses` config.
     */
    private function profile(mixed $userId = null, array $responses = []): DefaultResponseProfile
    {
        $guard = $this->createMock(Guard::class);
        $guard->method('id')->willReturn($userId);

        $factory = $this->createMock(Factory::class);
        $factory->method('guard')->willReturn($guard);

        return new DefaultResponseProfile($factory, new Repository(['rememberry' => ['responses' => $responses]]));
    }

    private function stores(Response|StreamedResponse|BinaryFileResponse $response, mixed $userId = null, array $responses = []): bool
    {
        return $this->profile($userId, $responses)->shouldStore(Request::create('/page'), $response);
    }

    // ── shouldCache ──────────────────────────────────────────────────────────

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function methods(): array
    {
        return [
            'GET' => ['GET', true],
            'HEAD' => ['HEAD', true],
            'POST' => ['POST', false],
            'PUT' => ['PUT', false],
            'PATCH' => ['PATCH', false],
            'DELETE' => ['DELETE', false],
            'OPTIONS' => ['OPTIONS', false],
        ];
    }

    #[DataProvider('methods')]
    public function test_only_get_and_head_requests_are_cached(string $method, bool $expected): void
    {
        $this->assertSame($expected, $this->profile()->shouldCache(Request::create('/page', $method)));
    }

    public function test_a_get_request_with_a_body_is_not_cached(): void
    {
        $request = Request::create('/page', 'GET', server: ['CONTENT_TYPE' => 'application/json'], content: '{"a":1}');

        $this->assertFalse($this->profile()->shouldCache($request));
    }

    public function test_a_head_request_with_a_body_is_not_cached(): void
    {
        $request = Request::create('/page', 'HEAD', content: 'abc');

        $this->assertFalse($this->profile()->shouldCache($request));
    }

    public function test_a_get_request_with_an_empty_body_is_cached(): void
    {
        $this->assertTrue($this->profile()->shouldCache(Request::create('/page', 'GET', content: '')));
    }

    public function test_a_post_that_is_overridden_to_get_is_not_cached(): void
    {
        // What Laravel does with `_method=GET` on a POST: `getMethod()` says GET, the client really sent POST.
        $request = new class extends Request
        {
            public function getMethod(): string
            {
                return 'GET';
            }
        };
        $request = $request::create('/page', 'POST');

        $this->assertSame('GET', $request->getMethod());
        $this->assertSame('POST', $request->getRealMethod());
        $this->assertFalse($this->profile()->shouldCache($request));
    }

    public function test_a_request_with_credentials_and_no_user_is_not_cached(): void
    {
        $request = Request::create('/page', 'GET', server: ['HTTP_AUTHORIZATION' => 'Bearer abc']);

        $this->assertFalse($this->profile(null)->shouldCache($request));
    }

    public function test_any_authorization_scheme_counts_as_credentials(): void
    {
        $request = Request::create('/page', 'GET', server: ['HTTP_AUTHORIZATION' => 'Basic dTpw']);

        $this->assertFalse($this->profile(null)->shouldCache($request));
    }

    public function test_a_request_with_credentials_and_a_user_is_cached(): void
    {
        $request = Request::create('/page', 'GET', server: ['HTTP_AUTHORIZATION' => 'Bearer abc']);

        $this->assertTrue($this->profile(7)->shouldCache($request));
    }

    public function test_a_guest_request_without_credentials_is_cached(): void
    {
        $this->assertTrue($this->profile(null)->shouldCache(Request::create('/page')));
    }

    // ── shouldStore ──────────────────────────────────────────────────────────

    /**
     * @return array<string, array{0: int, 1: bool}>
     */
    public static function statuses(): array
    {
        return [
            '200' => [200, true],
            '201' => [201, true],
            '204' => [204, true],
            '301' => [301, false],
            '302' => [302, false],
            '304' => [304, false],
            '404' => [404, false],
            '422' => [422, false],
            '500' => [500, false],
            '503' => [503, false],
        ];
    }

    #[DataProvider('statuses')]
    public function test_only_a_successful_status_is_stored(int $status, bool $expected): void
    {
        $this->assertSame($expected, $this->stores(new Response('', $status)));
    }

    public function test_a_response_that_sets_a_cookie_is_not_stored(): void
    {
        $response = new Response('x');
        $response->headers->setCookie(new Cookie('session', 'abc'));

        $this->assertFalse($this->stores($response));
    }

    public function test_a_streamed_response_is_not_stored(): void
    {
        $this->assertFalse($this->stores(new StreamedResponse(fn () => print 'x')));
    }

    public function test_a_file_response_is_not_stored(): void
    {
        $this->assertFalse($this->stores(new BinaryFileResponse(__FILE__)));
    }

    public function test_a_response_marked_no_store_is_not_stored(): void
    {
        $this->assertFalse($this->stores(new Response('x', 200, ['Cache-Control' => 'no-store'])));
    }

    public function test_a_response_marked_private_is_not_stored(): void
    {
        $this->assertFalse($this->stores(new Response('x', 200, ['Cache-Control' => 'private, max-age=60'])));
    }

    public function test_a_public_response_is_stored(): void
    {
        $this->assertTrue($this->stores(new Response('x', 200, ['Cache-Control' => 'public, max-age=60'])));
    }

    public function test_a_response_without_a_cache_control_header_is_stored(): void
    {
        // Symfony adds `no-cache, private` when the app sets none. That is not the app's choice.
        $response = new Response('x');

        $this->assertSame('no-cache, private', $response->headers->get('Cache-Control'));
        $this->assertTrue($this->stores($response));
    }

    public function test_the_default_that_comes_with_a_last_modified_header_is_stored(): void
    {
        $response = new Response('x', 200, ['Last-Modified' => 'Wed, 21 Oct 2026 07:28:00 GMT']);

        $this->assertSame('private, must-revalidate', $response->headers->get('Cache-Control'));
        $this->assertTrue($this->stores($response));
    }

    public function test_a_private_response_with_a_max_age_is_not_stored(): void
    {
        $this->assertFalse($this->stores(new Response('x', 200, ['Cache-Control' => 'max-age=60, private'])));
    }

    public function test_no_store_is_refused_even_next_to_the_default_directives(): void
    {
        $this->assertFalse($this->stores(new Response('x', 200, ['Cache-Control' => 'no-cache, private, no-store'])));
    }

    // ── session token ────────────────────────────────────────────────────────

    private function requestWithSession(): Request
    {
        $session = new Store('test', new ArraySessionHandler(10));
        $session->start();

        $request = Request::create('/page');
        $request->setLaravelSession($session);

        return $request;
    }

    public function test_a_body_that_holds_the_session_token_is_not_stored(): void
    {
        $request = $this->requestWithSession();
        $token = $request->session()->token();

        $this->assertNotEmpty($token);
        $this->assertFalse($this->profile()->shouldStore($request, new Response('<input name="_token" value="'.$token.'">')));
    }

    public function test_a_body_without_the_session_token_is_stored_even_with_a_session(): void
    {
        $this->assertTrue($this->profile()->shouldStore($this->requestWithSession(), new Response('<p>hello</p>')));
    }

    public function test_a_request_without_a_session_stores_as_usual(): void
    {
        $this->assertTrue($this->profile()->shouldStore(Request::create('/page'), new Response('<p>hello</p>')));
    }

    // ── max_bytes ────────────────────────────────────────────────────────────

    public function test_a_body_at_the_limit_is_stored(): void
    {
        $this->assertTrue($this->stores(new Response(str_repeat('x', 10)), responses: ['max_bytes' => 10]));
    }

    public function test_a_body_over_the_limit_is_not_stored(): void
    {
        $this->assertFalse($this->stores(new Response(str_repeat('x', 11)), responses: ['max_bytes' => 10]));
    }

    public function test_a_limit_of_zero_turns_the_limit_off(): void
    {
        $this->assertTrue($this->stores(new Response(str_repeat('x', 5000000)), responses: ['max_bytes' => 0]));
    }

    public function test_the_default_limit_is_one_mebibyte(): void
    {
        $this->assertTrue($this->stores(new Response(str_repeat('x', 1048576))));
        $this->assertFalse($this->stores(new Response(str_repeat('x', 1048577))));
    }
}
