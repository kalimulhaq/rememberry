<?php

namespace Kalimulhaq\Rememberry\Support;

use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Kalimulhaq\Rememberry\Contracts\KeyScope;

/**
 * The default scope: the id of the authenticated user of the default guard.
 *
 * - A guest gets `unone`, so guests share one entry and never share with a user.
 * - A shared call adds nothing.
 */
class AuthKeyScope implements KeyScope
{
    public function __construct(protected AuthFactory $auth) {}

    /**
     * @return array<int, string>
     */
    public function parts(bool $shared): array
    {
        if ($shared) {
            return [];
        }

        return ['u'.($this->auth->guard()->id() ?? 'none')];
    }
}
