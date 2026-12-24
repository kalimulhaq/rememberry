<?php

namespace Kalimulhaq\Rememberry\Support;

use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Config\Repository as Config;
use Kalimulhaq\Rememberry\Contracts\KeyScope;

/**
 * The default scope: the default guard and the id of its authenticated user.
 *
 * - The guard name is part of the key, so equal ids on two guards (for example `web` and `portal`) never share an entry.
 * - A guest gets one `guest` part on every guard, so guests share one entry and never share with a user.
 * - A shared call adds nothing.
 */
class AuthKeyScope implements KeyScope
{
    public function __construct(protected AuthFactory $auth, protected Config $config) {}

    /**
     * @return array<int, string>
     */
    public function parts(bool $shared): array
    {
        if ($shared) {
            return [];
        }

        $id = $this->auth->guard()->id();

        if ($id === null) {
            return ['guest'];
        }

        // `Auth::shouldUse()` writes the default guard into this config key, so it is the name `guard()` just used.
        return ['g'.$this->config->get('auth.defaults.guard'), 'u'.$id];
    }
}
