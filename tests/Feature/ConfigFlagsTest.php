<?php

namespace Kalimulhaq\Rememberry\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Kalimulhaq\Rememberry\Contracts\KeyScope;
use Kalimulhaq\Rememberry\Support\AuthKeyScope;
use Kalimulhaq\Rememberry\Support\Facades\Rememberry;
use Kalimulhaq\Rememberry\Tests\TestCase;

/**
 * Covers the config keys: their defaults, and what each one changes.
 */
class ConfigFlagsTest extends TestCase
{
    private function counter(int &$calls, mixed $value = 'x'): \Closure
    {
        return function () use (&$calls, $value) {
            $calls++;

            return $value;
        };
    }

    /**
     * Runs a call, moves the clock, runs it again and reports whether the second one refreshed.
     *
     * Pick a number of seconds inside the stale window, so a refresh is the only way to a second run.
     *
     * @param  array<string, mixed>  $options
     */
    private function refreshesAfter(int $seconds, array $options = []): bool
    {
        $calls = 0;

        Rememberry::remember('stats.customers', [], $this->counter($calls), ...$options);
        $this->travelSeconds($seconds);
        Rememberry::remember('stats.customers', [], $this->counter($calls), ...$options);
        $this->runDeferred();

        return $calls === 2;
    }

    // ── defaults ─────────────────────────────────────────────────────────────

    public function test_defaults(): void
    {
        $this->assertTrue(config('rememberry.enabled'));
        $this->assertNull(config('rememberry.store'));
        $this->assertSame('rememberry', config('rememberry.prefix'));
        $this->assertSame(60, config('rememberry.fresh'));
        $this->assertSame(60, config('rememberry.stale'));
        $this->assertSame(60, config('rememberry.lock.hold'));
        $this->assertSame(15, config('rememberry.lock.wait'));
        $this->assertFalse(config('rememberry.cache_null'));
        $this->assertSame(AuthKeyScope::class, config('rememberry.scope'));
        $this->assertSame([], config('rememberry.namespaces'));
    }

    public function test_default_scope_is_resolved_from_the_container(): void
    {
        $this->assertInstanceOf(AuthKeyScope::class, app(KeyScope::class));
    }

    // ── enabled ──────────────────────────────────────────────────────────────

    public function test_disabled_runs_the_callback_every_time_and_stores_nothing(): void
    {
        config()->set('rememberry.enabled', false);
        $calls = 0;

        Rememberry::remember('stats.customers', [], $this->counter($calls));
        Rememberry::remember('stats.customers', [], $this->counter($calls));

        $this->assertSame(2, $calls);

        config()->set('rememberry.enabled', true);

        Rememberry::remember('stats.customers', [], $this->counter($calls));

        $this->assertSame(3, $calls, 'nothing was stored while the cache was off');
    }

    public function test_disabled_still_returns_the_callback_result(): void
    {
        config()->set('rememberry.enabled', false);

        $this->assertSame('fresh', Rememberry::remember('stats.customers', [], fn () => 'fresh'));
    }

    // ── store and prefix ─────────────────────────────────────────────────────

    public function test_store_selects_where_the_entries_are_written(): void
    {
        $this->useStore('file-test');

        Rememberry::remember('stats.customers', [], fn () => 'x');

        $this->assertNotEmpty($this->app['files']->allFiles($this->fileCachePath));
    }

    public function test_default_store_is_used_when_the_store_is_null(): void
    {
        Rememberry::remember('stats.customers', [], fn () => 'x');

        $this->assertFalse($this->app['files']->exists($this->fileCachePath), 'the file store was never written to');
    }

    public function test_prefix_starts_every_key(): void
    {
        $this->useStore('database-test');
        config()->set('rememberry.prefix', 'custom');

        Rememberry::remember('stats.customers', [], fn () => 'x');

        $keys = DB::table('cache')->pluck('key');

        $this->assertNotEmpty($keys);
        $this->assertTrue($keys->every(fn (string $key) => str_contains($key, 'custom:')));
        $this->assertFalse($keys->contains(fn (string $key) => str_contains($key, 'rememberry:')));
    }

    // ── cache_null ───────────────────────────────────────────────────────────

    public function test_null_result_runs_every_call_by_default(): void
    {
        $calls = 0;

        Rememberry::remember('lookup', [], $this->counter($calls, null));
        $result = Rememberry::remember('lookup', [], $this->counter($calls, null));

        $this->assertNull($result);
        $this->assertSame(2, $calls);
    }

    public function test_null_result_is_remembered_when_the_config_is_on(): void
    {
        config()->set('rememberry.cache_null', true);
        $calls = 0;

        Rememberry::remember('lookup', [], $this->counter($calls, null));
        $result = Rememberry::remember('lookup', [], $this->counter($calls, null));

        $this->assertNull($result);
        $this->assertSame(1, $calls);
    }

    public function test_null_result_is_remembered_when_the_call_asks_for_it(): void
    {
        $calls = 0;

        Rememberry::remember('lookup', [], $this->counter($calls, null), cacheNull: true);
        Rememberry::remember('lookup', [], $this->counter($calls, null), cacheNull: true);

        $this->assertSame(1, $calls);
    }

    public function test_call_can_turn_null_caching_off_when_the_config_is_on(): void
    {
        config()->set('rememberry.cache_null', true);
        $calls = 0;

        Rememberry::remember('lookup', [], $this->counter($calls, null), cacheNull: false);
        Rememberry::remember('lookup', [], $this->counter($calls, null), cacheNull: false);

        $this->assertSame(2, $calls);
    }

    public function test_null_caching_does_not_change_other_values(): void
    {
        config()->set('rememberry.cache_null', true);

        foreach ([['a' => 1], [], 'text', 0, false, 1.5] as $index => $value) {
            $calls = 0;

            $first = Rememberry::remember('values.'.$index, [], $this->counter($calls, $value));
            $second = Rememberry::remember('values.'.$index, [], $this->counter($calls, $value));

            $this->assertSame($value, $first);
            $this->assertSame($value, $second);
            $this->assertSame(1, $calls);
        }
    }

    public function test_entries_written_with_null_caching_off_are_not_read_with_it_on(): void
    {
        $calls = 0;

        $first = Rememberry::remember('lookup', ['a' => 1], $this->counter($calls, 'abc'), cacheNull: false);
        $second = Rememberry::remember('lookup', ['a' => 1], $this->counter($calls, 'abc'), cacheNull: true);

        $this->assertSame('abc', $first);
        $this->assertSame('abc', $second);
        $this->assertSame(2, $calls, 'the other mode starts its own entry');
    }

    public function test_entries_written_with_null_caching_on_are_not_read_with_it_off(): void
    {
        $calls = 0;

        $first = Rememberry::remember('lookup', ['a' => 1], $this->counter($calls, 'abc'), cacheNull: true);
        $second = Rememberry::remember('lookup', ['a' => 1], $this->counter($calls, 'abc'), cacheNull: false);

        $this->assertSame('abc', $first);
        $this->assertSame('abc', $second, 'the wrapper is never returned');
        $this->assertSame(2, $calls);
    }

    public function test_changing_the_null_caching_config_keeps_every_result_as_it_was_returned(): void
    {
        $calls = 0;

        $before = Rememberry::remember('lookup', [], $this->counter($calls, ['a' => 1]));
        config()->set('rememberry.cache_null', true);
        $after = Rememberry::remember('lookup', [], $this->counter($calls, ['a' => 1]));
        $again = Rememberry::remember('lookup', [], $this->counter($calls, ['a' => 1]));

        $this->assertSame(['a' => 1], $before);
        $this->assertSame(['a' => 1], $after);
        $this->assertSame(['a' => 1], $again);
        $this->assertSame(2, $calls, 'one entry per mode, each served from the cache after its first call');
    }

    // ── windows ──────────────────────────────────────────────────────────────

    public function test_default_windows_apply_when_nothing_is_set(): void
    {
        $this->assertFalse($this->refreshesAfter(30), 'still fresh at 30 seconds of 60');
    }

    public function test_default_windows_refresh_inside_the_stale_window(): void
    {
        $this->assertTrue($this->refreshesAfter(90), 'stale at 90 seconds');
    }

    public function test_namespace_windows_override_the_defaults(): void
    {
        config()->set('rememberry.namespaces', ['stats.customers' => ['fresh' => 10, 'stale' => 100]]);

        $this->assertTrue($this->refreshesAfter(30), 'the namespace is stale at 30 seconds');
    }

    public function test_namespace_entry_can_set_one_window_only(): void
    {
        config()->set('rememberry.namespaces', ['stats.customers' => ['fresh' => 200]]);

        $this->assertFalse($this->refreshesAfter(100), 'fresh comes from the namespace, so 100 seconds is fresh');
    }

    public function test_namespace_entry_does_not_apply_to_a_parent_or_child_namespace(): void
    {
        config()->set('rememberry.namespaces', ['stats' => ['fresh' => 1, 'stale' => 1]]);

        $this->assertFalse($this->refreshesAfter(30), 'stats.customers keeps the defaults');
    }

    public function test_call_windows_override_the_namespace(): void
    {
        config()->set('rememberry.namespaces', ['stats.customers' => ['fresh' => 200, 'stale' => 200]]);

        $this->assertTrue($this->refreshesAfter(30, ['fresh' => 5, 'stale' => 100]), 'the call makes it stale at 30 seconds');
    }
}
