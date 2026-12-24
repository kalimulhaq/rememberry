<?php

namespace Kalimulhaq\Rememberry\Tests\Fixtures\Profiles;

use Illuminate\Http\Request;
use Kalimulhaq\Rememberry\Contracts\ResponseProfile;
use Symfony\Component\HttpFoundation\Response;

/**
 * A profile that caches every request method and every successful response.
 */
class AllowAnyMethodProfile implements ResponseProfile
{
    public function shouldCache(Request $request): bool
    {
        return true;
    }

    public function shouldStore(Request $request, Response $response): bool
    {
        return $response->isSuccessful();
    }
}
