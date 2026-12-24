<?php

namespace Kalimulhaq\Rememberry\Support;

use BackedEnum;
use DateTimeInterface;
use Illuminate\Contracts\Support\Arrayable;
use InvalidArgumentException;
use Kalimulhaq\Rememberry\Contracts\KeyScope;
use Stringable;
use UnitEnum;

/**
 * Builds a cache key from the namespace, its version, the scope and the call's inputs.
 *
 * Key shape: `{prefix}:{namespace}:{version}:{scope parts...}:{hash of the normalized parts}`.
 */
class KeyBuilder
{
    public function __construct(
        protected VersionStore $versions,
        protected KeyScope $scope,
        protected string $prefix,
    ) {}

    /**
     * @param  array<int|string, mixed>  $parts  Every input that changes the result.
     * @param  bool  $shared  True only when the result cannot depend on who is asking.
     * @param  bool  $cacheNull  True when a null result is stored in a wrapper. A wrapped entry and a plain entry
     *                           have different shapes, so the mode is part of the key and one never reads the other.
     */
    public function make(string $namespace, array $parts, bool $shared = false, bool $cacheNull = false): string
    {
        // The marker cannot start a JSON text, so no set of parts gives a key of the other mode.
        $hashed = ($cacheNull ? 'null-cached:' : '').json_encode($this->normalize($parts), JSON_THROW_ON_ERROR);

        $segments = [
            $this->prefix,
            $namespace,
            'v'.$this->versions->get($namespace),
            ...$this->scope->parts($shared),
            hash('sha256', $hashed),
        ];

        return implode(':', $segments);
    }

    /**
     * Makes equal inputs give equal keys: associative keys are sorted, list order is kept.
     *
     * Valid: scalars, null, arrays, enums, `Arrayable`, `DateTimeInterface`, `Stringable`.
     * Invalid: any other object, which throws.
     */
    protected function normalize(mixed $value): mixed
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value->name;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d\TH:i:s.uP');
        }

        // Arrayable comes before Stringable: a Collection is both, and its array is the better key.
        if ($value instanceof Arrayable) {
            $value = $value->toArray();
        }

        if ($value instanceof Stringable) {
            return (string) $value;
        }

        if (is_array($value)) {
            $normalized = array_map(fn (mixed $item) => $this->normalize($item), $value);

            if (! array_is_list($normalized)) {
                ksort($normalized);
            }

            return $normalized;
        }

        if ($value === null || is_scalar($value)) {
            return $value;
        }

        throw new InvalidArgumentException('A cache key part must be a scalar, null, an array, an enum, Arrayable, DateTimeInterface or Stringable.');
    }
}
