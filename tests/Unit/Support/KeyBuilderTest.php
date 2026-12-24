<?php

namespace Kalimulhaq\Rememberry\Tests\Unit\Support;

use Carbon\CarbonImmutable;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Kalimulhaq\Rememberry\Contracts\KeyScope;
use Kalimulhaq\Rememberry\Support\KeyBuilder;
use Kalimulhaq\Rememberry\Support\VersionStore;
use Kalimulhaq\Rememberry\Tests\Fixtures\Enums\Mode;
use Kalimulhaq\Rememberry\Tests\Fixtures\Enums\Status;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

class KeyBuilderTest extends TestCase
{
    private VersionStore $versions;

    private object $scope;

    protected function setUp(): void
    {
        parent::setUp();

        $this->versions = new VersionStore(new Repository(new ArrayStore), 'rememberry');

        // Records the flag it was asked with, and adds one part unless the call is shared.
        $this->scope = new class implements KeyScope
        {
            public ?bool $asked = null;

            public function parts(bool $shared): array
            {
                $this->asked = $shared;

                return $shared ? [] : ['u7'];
            }
        };
    }

    private function builder(string $prefix = 'rememberry'): KeyBuilder
    {
        return new KeyBuilder($this->versions, $this->scope, $prefix);
    }

    private function key(array $parts, string $namespace = 'stats.customers', bool $shared = false): string
    {
        return $this->builder()->make($namespace, $parts, $shared);
    }

    // ── key shape ────────────────────────────────────────────────────────────

    public function test_key_holds_prefix_namespace_version_scope_and_hash(): void
    {
        $token = $this->versions->get('stats.customers');

        $this->assertMatchesRegularExpression(
            '/^rememberry:stats\.customers:v'.preg_quote($token, '/').':u7:[0-9a-f]{64}$/',
            $this->key(['a' => 1]),
        );
    }

    public function test_prefix_is_the_first_segment(): void
    {
        $this->assertStringStartsWith('custom:stats.customers:', $this->builder('custom')->make('stats.customers', []));
    }

    public function test_shared_call_leaves_the_user_part_out(): void
    {
        $this->assertDoesNotMatchRegularExpression('/:u7:/', $this->key([], shared: true));
        $this->assertTrue($this->scope->asked);
    }

    public function test_scope_is_asked_with_the_shared_flag(): void
    {
        $this->key([]);

        $this->assertFalse($this->scope->asked);
    }

    public function test_null_caching_gives_a_different_key_of_the_same_shape(): void
    {
        $off = $this->builder()->make('stats.customers', ['a' => 1], cacheNull: false);
        $on = $this->builder()->make('stats.customers', ['a' => 1], cacheNull: true);

        $this->assertNotSame($off, $on);
        $this->assertMatchesRegularExpression('/^rememberry:stats\.customers:v.+:u7:[0-9a-f]{64}$/', $on);
        $this->assertSame($off, $this->key(['a' => 1]), 'null caching is off by default');
    }

    // ── equal and different inputs ───────────────────────────────────────────

    public function test_same_parts_give_the_same_key(): void
    {
        $this->assertSame($this->key(['a' => 1, 'b' => [1, 2]]), $this->key(['a' => 1, 'b' => [1, 2]]));
    }

    public function test_associative_order_does_not_change_the_key(): void
    {
        $this->assertSame($this->key(['a' => 1, 'b' => 2]), $this->key(['b' => 2, 'a' => 1]));
    }

    public function test_nested_associative_order_does_not_change_the_key(): void
    {
        $this->assertSame(
            $this->key(['filter' => ['x' => 1, 'y' => ['p' => 1, 'q' => 2]]]),
            $this->key(['filter' => ['y' => ['q' => 2, 'p' => 1], 'x' => 1]]),
        );
    }

    public function test_list_order_changes_the_key(): void
    {
        $this->assertNotSame($this->key([1, 2, 3]), $this->key([3, 2, 1]));
    }

    public function test_different_parts_give_different_keys(): void
    {
        $this->assertNotSame($this->key(['status' => 'active']), $this->key(['status' => 'closed']));
    }

    public function test_different_namespaces_give_different_keys(): void
    {
        $this->assertNotSame($this->key([], 'stats.customers'), $this->key([], 'stats.leads'));
    }

    public function test_int_and_numeric_string_give_different_keys(): void
    {
        $this->assertNotSame($this->key(['id' => 1]), $this->key(['id' => '1']));
    }

    public function test_bumped_namespace_gives_a_different_key(): void
    {
        $before = $this->key([]);

        $this->versions->bump('stats.customers');

        $this->assertNotSame($before, $this->key([]));
    }

    public function test_bump_of_another_namespace_keeps_the_key(): void
    {
        $before = $this->key([]);

        $this->versions->bump('stats.leads');

        $this->assertSame($before, $this->key([]));
    }

    // ── normalized types ─────────────────────────────────────────────────────

    public function test_backed_enum_is_its_value(): void
    {
        $this->assertSame($this->key(['status' => 'active']), $this->key(['status' => Status::ACTIVE]));
    }

    public function test_unit_enum_is_its_name(): void
    {
        $this->assertSame($this->key(['mode' => 'FAST']), $this->key(['mode' => Mode::FAST]));
        $this->assertNotSame($this->key(['mode' => Mode::FAST]), $this->key(['mode' => Mode::SLOW]));
    }

    public function test_date_time_is_its_instant(): void
    {
        $this->assertSame(
            $this->key(['at' => CarbonImmutable::parse('2026-01-01 10:00:00', 'UTC')]),
            $this->key(['at' => CarbonImmutable::parse('2026-01-01 10:00:00', 'UTC')]),
        );
        $this->assertNotSame(
            $this->key(['at' => CarbonImmutable::parse('2026-01-01 10:00:00', 'UTC')]),
            $this->key(['at' => CarbonImmutable::parse('2026-01-01 10:00:01', 'UTC')]),
        );
    }

    public function test_stringable_is_its_string(): void
    {
        $this->assertSame($this->key(['q' => 'abc']), $this->key(['q' => Str::of('abc')]));
    }

    public function test_arrayable_is_its_array(): void
    {
        $this->assertSame($this->key(['ids' => [1, 2, 3]]), $this->key(['ids' => collect([1, 2, 3])]));
    }

    public function test_null_and_scalars_are_accepted(): void
    {
        $this->assertNotEmpty($this->key(['a' => null, 'b' => true, 'c' => 1.5, 'd' => 'x', 'e' => 3]));
    }

    #[DataProvider('invalidParts')]
    public function test_other_objects_throw(mixed $part): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->key(['part' => $part]);
    }

    public function test_object_nested_in_an_array_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->key(['filter' => ['deep' => [new stdClass]]]);
    }

    public static function invalidParts(): array
    {
        return [
            'plain object' => [new stdClass],
            'closure' => [fn () => 1],
        ];
    }
}
