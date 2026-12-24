<?php

namespace Kalimulhaq\Rememberry\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps one route out of the response cache, for example inside a cached group.
 *
 * Use it as `rememberry.nocache`. It works listed before or after `rememberry.cache`.
 * `withoutMiddleware('rememberry.cache')` does not remove a cache middleware that has
 * parameters, because Laravel matches an excluded name as an exact string.
 */
class DoNotCacheResponse
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set(CacheResponse::SKIP, true);

        return $next($request);
    }
}
