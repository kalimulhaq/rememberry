<?php

namespace Kalimulhaq\Rememberry\Tests\Fixtures\Scopes;

use Kalimulhaq\Rememberry\Contracts\KeyScope;

/**
 * A custom scope for tests: the tenant comes from `config('tests.tenant')`, like a company would.
 */
class TenantKeyScope implements KeyScope
{
    public function parts(bool $shared): array
    {
        return ['t'.config('tests.tenant', 'none')];
    }
}
