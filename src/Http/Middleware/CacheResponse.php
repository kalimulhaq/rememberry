<?php

namespace Kalimulhaq\Rememberry\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Kalimulhaq\Rememberry\Contracts\ResponseProfile;
use Kalimulhaq\Rememberry\Rememberry;
use Kalimulhaq\Rememberry\Support\ResponseEnvelope;
use Symfony\Component\HttpFoundation\Response;

/**
 * Remembers the response of a route, so the controller does not run again for the same request.
 *
 * - Use it as `rememberry.cache`, `rememberry.cache:300`, `rememberry.cache:300,reports` or
 *   `rememberry.cache:300,reports,shared`: the fresh seconds, the namespace, and `shared` to give
 *   every user one entry. `CacheResponse::using()` builds the same string.
 * - The rest of the request is the callback of `Rememberry::remember()`, so a cold key is computed
 *   once, a bump of the namespace starts new entries, and the kill switch turns it off.
 * - The window is fresh only. There is no refresh after the response for a route.
 * - List it after the middleware that signs the user in, because the user part of the key is read
 *   when this middleware starts.
 */
class CacheResponse
{
    /**
     * The request attribute `DoNotCacheResponse` sets so nothing is stored for the request.
     */
    public const SKIP = 'rememberry.skip';

    /**
     * The request attribute set once the response has been handed back. A callback that runs after it does nothing.
     */
    public const HANDLED = 'rememberry.handled';

    /**
     * The response headers that are kept when the config has no `responses.headers`.
     *
     * @var array<int, string>
     */
    public const HEADERS = [
        'content-type',
        'content-language',
        'etag',
        'last-modified',
        'cache-control',
        'content-disposition',
        'content-security-policy',
        'content-security-policy-report-only',
        'x-content-type-options',
        'x-frame-options',
        'referrer-policy',
        'permissions-policy',
    ];

    public function __construct(
        protected Rememberry $rememberry,
        protected ResponseProfile $profile,
        protected Config $config,
    ) {}

    /**
     * The middleware string for a route, for example `CacheResponse::using(fresh: 300, namespace: 'reports')`.
     */
    public static function using(?int $fresh = null, ?string $namespace = null, bool $shared = false): string
    {
        $parameters = [$fresh === null ? '' : (string) $fresh, $namespace ?? '', $shared ? 'shared' : ''];

        while ($parameters !== [] && end($parameters) === '') {
            array_pop($parameters);
        }

        return $parameters === [] ? static::class : static::class.':'.implode(',', $parameters);
    }

    public function handle(Request $request, Closure $next, string ...$parameters): Response
    {
        if (! $this->rememberry->enabled() || $request->attributes->has(self::SKIP) || ! $this->profile->shouldCache($request)) {
            return $next($request);
        }

        [$fresh, $namespace, $shared] = $this->options($parameters);

        $live = null;

        $cached = $this->rememberry->remember(
            $namespace,
            $this->keyParts($request),
            function () use ($request, $next, &$live) {
                // A late call, such as a refresh after the response, must not run the request again.
                if ($request->attributes->has(self::HANDLED)) {
                    return null;
                }

                /** @var Response $live */
                $live = $next($request);

                if ($request->attributes->has(self::SKIP) || ! $this->profile->shouldStore($request, $live)) {
                    return null;
                }

                return ResponseEnvelope::make($live, $this->headers());
            },
            shared: $shared,
            fresh: $fresh,
            stale: 0,
            cacheNull: false,
        );

        $request->attributes->set(self::HANDLED, true);

        if ($live !== null) {
            return $this->mark($live, 'miss');
        }

        if (ResponseEnvelope::is($cached)) {
            return $this->mark(ResponseEnvelope::response($cached), 'hit');
        }

        // Nothing usable came out of the cache and the request did not run: run it once, uncached.
        return $next($request);
    }

    /**
     * @param  array<int, string>  $parameters
     * @return array{0: int|null, 1: string, 2: bool}
     */
    protected function options(array $parameters): array
    {
        [$fresh, $namespace, $shared] = array_pad($parameters, 3, '');

        if ($fresh !== '' && ! ctype_digit($fresh)) {
            throw new InvalidArgumentException("The fresh window of the response cache must be a number of seconds, [{$fresh}] given.");
        }

        if ($shared !== '' && $shared !== 'shared') {
            throw new InvalidArgumentException("The third parameter of the response cache must be [shared] or empty, [{$shared}] given.");
        }

        $configured = $this->config->get('rememberry.responses.fresh');

        return [
            $fresh !== '' ? (int) $fresh : ($configured === null ? null : (int) $configured),
            $namespace !== '' ? $namespace : (string) $this->config->get('rememberry.responses.namespace', 'responses'),
            $shared === 'shared',
        ];
    }

    /**
     * Everything about the request that can change the response, apart from the user. The user is the scope.
     *
     * @return array<string, mixed>
     */
    protected function keyParts(Request $request): array
    {
        $vary = [];

        foreach ((array) $this->config->get('rememberry.responses.vary', []) as $name) {
            $vary[strtolower((string) $name)] = $request->headers->get((string) $name);
        }

        return [
            'method' => $request->getMethod(),
            'host' => $request->getHttpHost(),
            'path' => $request->getPathInfo(),
            'query' => (string) $request->getQueryString(),
            'json' => $request->expectsJson(),
            'vary' => $vary,
        ];
    }

    /**
     * @return array<int, string>
     */
    protected function headers(): array
    {
        return array_map(strval(...), (array) $this->config->get('rememberry.responses.headers', self::HEADERS));
    }

    protected function mark(Response $response, string $state): Response
    {
        $name = $this->config->get('rememberry.responses.hit_header');

        if (is_string($name) && $name !== '') {
            $response->headers->set($name, $state);
        }

        return $response;
    }
}
