<?php

namespace Kalimulhaq\Rememberry\Support;

use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Request;
use Kalimulhaq\Rememberry\Contracts\ResponseProfile;
use Symfony\Component\HttpFoundation\Response;

/**
 * The default profile of the response cache.
 *
 * A request is cached when:
 * - it is a GET or a HEAD request, as sent and not as overridden by `_method`, with no body (the key holds no body, so a request with one could get another body's page),
 * - it does not carry an `Authorization` header while the default guard has no user. The
 *   caller is then someone the scope cannot tell apart, so the guest entry must not be used.
 *
 * A response is stored when:
 * - its status is successful,
 * - it sets no cookie,
 * - it has a body (a streamed or file response does not),
 * - the body does not hold the CSRF token of the visitor's session (the page is for that visitor only),
 * - the app did not mark it `no-store` or `private` (the default Laravel adds when it sets none does not count),
 * - the body is not larger than `responses.max_bytes` (0 turns the limit off).
 */
class DefaultResponseProfile implements ResponseProfile
{
    public function __construct(protected AuthFactory $auth, protected Config $config) {}

    public function shouldCache(Request $request): bool
    {
        // Laravel lets `_method=GET` turn a POST into a GET, so the method the client really sent counts too.
        if (! in_array($request->getMethod(), ['GET', 'HEAD'], true) || ! in_array($request->getRealMethod(), ['GET', 'HEAD'], true)) {
            return false;
        }

        // Laravel reads the body of a JSON request even on GET, and the key holds no body.
        if ((string) $request->getContent() !== '') {
            return false;
        }

        return ! ($request->headers->has('Authorization') && $this->auth->guard()->id() === null);
    }

    public function shouldStore(Request $request, Response $response): bool
    {
        if (! $response->isSuccessful() || $response->headers->getCookies() !== []) {
            return false;
        }

        if ($this->forbidsSharing($response)) {
            return false;
        }

        $body = $response->getContent();

        if ($body === false || $this->containsSessionToken($request, $body)) {
            return false;
        }

        $max = (int) $this->config->get('rememberry.responses.max_bytes', 1048576);

        return $max <= 0 || strlen($body) <= $max;
    }

    /**
     * Whether the app itself marked the response `no-store` or `private`.
     *
     * A response that sets no Cache-Control gets one from Symfony (`no-cache, private`, or
     * `private, must-revalidate` when it has a Last-Modified or Expires header). That is the
     * framework saying nothing, not the app asking for privacy, so it does not count.
     */
    protected function forbidsSharing(Response $response): bool
    {
        if ($response->headers->hasCacheControlDirective('no-store')) {
            return true;
        }

        if (in_array($response->headers->get('Cache-Control'), ['no-cache, private', 'private, must-revalidate'], true)) {
            return false;
        }

        return $response->headers->hasCacheControlDirective('private');
    }

    /**
     * Whether the body holds the CSRF token of the visitor's session. Such a page is for that visitor only.
     */
    protected function containsSessionToken(Request $request, string $body): bool
    {
        if (! $request->hasSession()) {
            return false;
        }

        // A session that is not started has no token yet.
        $token = (string) $request->session()->token();

        return $token !== '' && str_contains($body, $token);
    }
}
