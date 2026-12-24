<?php

namespace Kalimulhaq\Rememberry\Contracts;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Decides which requests and which responses the response cache may use.
 *
 * `shouldCache()` runs before the route runs. `shouldStore()` runs after it, with the response
 * the route produced. A response that is not stored is still returned to the caller as it is.
 */
interface ResponseProfile
{
    /**
     * Whether the request may be served from the cache and its response stored.
     */
    public function shouldCache(Request $request): bool;

    /**
     * Whether the response of a request that ran may be stored.
     */
    public function shouldStore(Request $request, Response $response): bool;
}
