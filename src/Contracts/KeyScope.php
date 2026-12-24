<?php

namespace Kalimulhaq\Rememberry\Contracts;

/**
 * Adds the "who is asking" part to a cache key.
 *
 * Two callers get the same cached result only when their scope parts are equal. Return
 * a short, stable string per part, for example `u12` for a user or `c3` for a company.
 */
interface KeyScope
{
    /**
     * @param  bool  $shared  True when the caller says the result is the same for every caller.
     * @return array<int, string>
     */
    public function parts(bool $shared): array;
}
