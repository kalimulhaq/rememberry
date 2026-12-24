<?php

namespace Kalimulhaq\Rememberry\Tests\Feature;

use InvalidArgumentException;
use Kalimulhaq\Rememberry\Rememberry as RememberryInstance;
use Kalimulhaq\Rememberry\Support\Facades\Rememberry;
use Kalimulhaq\Rememberry\Tests\Fixtures\Enums\Status;
use Kalimulhaq\Rememberry\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class RememberryTest extends TestCase
{
    /**
     * A callback that counts its runs and returns `value-N`, N being the run number.
     */
    private function counter(int &$calls): \Closure
    {
        return function () use (&$calls) {
            $calls++;

            return 'value-'.$calls;
        };
    }

    // ── fresh, stale and expired ─────────────────────────────────────────────

    #[DataProvider('stores')]
    public function test_value_is_served_from_the_cache_while_fresh(string $store): void
    {
        $this->useStore($store);
        $calls = 0;

        $first = Rememberry::remember('stats.customers', ['a' => 1], $this->counter($calls), fresh: 60, stale: 60);
        $this->travelSeconds(59);
        $second = Rememberry::remember('stats.customers', ['a' => 1], $this->counter($calls), fresh: 60, stale: 60);

        $this->assertSame('value-1', $first);
        $this->assertSame('value-1', $second);
        $this->assertSame(1, $calls);
    }

    #[DataProvider('stores')]
    public function test_stale_value_is_served_and_refreshed_after_the_response(string $store): void
    {
        $this->useStore($store);
        $calls = 0;

        Rememberry::remember('stats.customers', [], $this->counter($calls), fresh: 10, stale: 20);
        $this->travelSeconds(11);

        $stale = Rememberry::remember('stats.customers', [], $this->counter($calls), fresh: 10, stale: 20);

        $this->assertSame('value-1', $stale, 'the old value is served at once');
        $this->assertSame(1, $calls, 'the refresh waits until after the response');

        $this->runDeferred();

        $this->assertSame(2, $calls);
        $this->assertSame('value-2', Rememberry::remember('stats.customers', [], $this->counter($calls), fresh: 10, stale: 20));
        $this->assertSame(2, $calls, 'the refreshed value is fresh again');
    }

    #[DataProvider('stores')]
    public function test_value_is_computed_again_after_both_windows(string $store): void
    {
        $this->useStore($store);
        $calls = 0;

        Rememberry::remember('stats.customers', [], $this->counter($calls), fresh: 10, stale: 20);
        $this->travelSeconds(31);

        $this->assertSame('value-2', Rememberry::remember('stats.customers', [], $this->counter($calls), fresh: 10, stale: 20));
        $this->assertSame(2, $calls);
    }

    #[DataProvider('stores')]
    public function test_failed_callback_is_not_cached(string $store): void
    {
        $this->useStore($store);

        try {
            Rememberry::remember('stats.customers', [], fn () => throw new RuntimeException('boom'));
            $this->fail('the exception should reach the caller');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertSame('ok', Rememberry::remember('stats.customers', [], fn () => 'ok'));
    }

    public function test_negative_windows_are_clamped_to_zero(): void
    {
        $calls = 0;

        $result = Rememberry::remember('stats.customers', [], $this->counter($calls), fresh: -5, stale: -5);

        $this->assertSame('value-1', $result);
    }

    // ── keys ─────────────────────────────────────────────────────────────────

    #[DataProvider('stores')]
    public function test_different_parts_are_cached_separately(string $store): void
    {
        $this->useStore($store);
        $calls = 0;

        $active = Rememberry::remember('stats.customers', ['status' => 'active'], $this->counter($calls));
        $closed = Rememberry::remember('stats.customers', ['status' => 'closed'], $this->counter($calls));
        $activeAgain = Rememberry::remember('stats.customers', ['status' => 'active'], $this->counter($calls));

        $this->assertSame('value-1', $active);
        $this->assertSame('value-2', $closed);
        $this->assertSame('value-1', $activeAgain);
        $this->assertSame(2, $calls);
    }

    #[DataProvider('stores')]
    public function test_associative_order_of_the_parts_does_not_matter(string $store): void
    {
        $this->useStore($store);
        $calls = 0;

        Rememberry::remember('stats.customers', ['a' => 1, 'b' => 2], $this->counter($calls));
        Rememberry::remember('stats.customers', ['b' => 2, 'a' => 1], $this->counter($calls));

        $this->assertSame(1, $calls);
    }

    public function test_enum_parts_are_accepted(): void
    {
        $calls = 0;

        Rememberry::remember('stats.customers', ['status' => Status::ACTIVE], $this->counter($calls));
        Rememberry::remember('stats.customers', ['status' => 'active'], $this->counter($calls));

        $this->assertSame(1, $calls);
    }

    public function test_namespaces_are_cached_separately(): void
    {
        $calls = 0;

        Rememberry::remember('stats.customers', [], $this->counter($calls));
        Rememberry::remember('stats.leads', [], $this->counter($calls));

        $this->assertSame(2, $calls);
    }

    public function test_object_part_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Rememberry::remember('stats.customers', ['model' => new \stdClass], fn () => 'x');
    }

    // ── values ───────────────────────────────────────────────────────────────

    #[DataProvider('storedValues')]
    public function test_non_null_values_are_cached_as_they_are(mixed $value): void
    {
        $calls = 0;
        $callback = function () use (&$calls, $value) {
            $calls++;

            return $value;
        };

        $first = Rememberry::remember('values', [], $callback);
        $second = Rememberry::remember('values', [], $callback);

        $this->assertSame($value, $first);
        $this->assertSame($value, $second);
        $this->assertSame(1, $calls);
    }

    public static function storedValues(): array
    {
        return [
            'array' => [['a' => 1, 'b' => [1, 2]]],
            'empty array' => [[]],
            'string' => ['text'],
            'empty string' => [''],
            'zero' => [0],
            'false' => [false],
            'float' => [1.5],
        ];
    }

    // ── facade and container ─────────────────────────────────────────────────

    public function test_facade_and_container_use_one_instance(): void
    {
        $this->assertInstanceOf(RememberryInstance::class, app('rememberry'));
        $this->assertSame(app('rememberry'), app('rememberry'));
        $this->assertSame(app('rememberry'), Rememberry::getFacadeRoot());
    }

    public function test_enabled_reports_the_switch_through_the_facade(): void
    {
        $this->assertTrue(Rememberry::enabled());

        config()->set('rememberry.enabled', false);

        $this->assertFalse(Rememberry::enabled());
    }
}
