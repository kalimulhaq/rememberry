<?php

namespace Kalimulhaq\Rememberry\Tests\Fixtures\Profiles;

use Illuminate\Http\Request;
use Kalimulhaq\Rememberry\Contracts\ResponseProfile;
use Symfony\Component\HttpFoundation\Response;

/**
 * A profile that looks at every request but never stores a response.
 */
class NeverStoreProfile implements ResponseProfile
{
    public function shouldCache(Request $request): bool
    {
        return true;
    }

    public function shouldStore(Request $request, Response $response): bool
    {
        return false;
    }
}
