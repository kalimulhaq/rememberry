<?php

namespace Kalimulhaq\Rememberry\Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Kalimulhaq\Rememberry\Support\Facades\Rememberry;
use Kalimulhaq\Rememberry\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Covers invalidation without cache tags, on every store the package supports.
 */
class BumpTest extends TestCase
{
    private function remember(string $namespace, int &$calls, array $parts = []): string
    {
        return Rememberry::remember($namespace, $parts, function () use (&$calls) {
            $calls++;

            return 'value-'.$calls;
        });
    }

    #[DataProvider('stores')]
    public function test_bump_starts_new_entries(string $store): void
    {
        $this->useStore($store);
        $calls = 0;

        $before = $this->remember('stats.customers', $calls);
        Rememberry::bump('stats.customers');
        $after = $this->remember('stats.customers', $calls);

        $this->assertSame('value-1', $before);
        $this->assertSame('value-2', $after);
    }

    #[DataProvider('stores')]
    public function test_new_entries_are_cached_after_a_bump(string $store): void
    {
        $this->useStore($store);
        $calls = 0;

        $this->remember('stats.customers', $calls);
        Rememberry::bump('stats.customers');
        $this->remember('stats.customers', $calls);
        $this->remember('stats.customers', $calls);

        $this->assertSame(2, $calls);
    }

    #[DataProvider('stores')]
    public function test_every_bump_starts_new_entries(string $store): void
    {
        $this->useStore($store);
        $calls = 0;

        $this->remember('stats.customers', $calls);
        Rememberry::bump('stats.customers');
        $this->remember('stats.customers', $calls);
        Rememberry::bump('stats.customers');
        $third = $this->remember('stats.customers', $calls);

        $this->assertSame('value-3', $third);
    }

    #[DataProvider('stores')]
    public function test_first_bump_of_a_namespace_works(string $store): void
    {
        // An increment of a missing key stores nothing on the database store. A bump must not rely on one.
        $this->useStore($store);
        $calls = 0;

        Rememberry::bump('stats.customers');
        $this->remember('stats.customers', $calls);
        $this->remember('stats.customers', $calls);

        $this->assertSame(1, $calls);

        Rememberry::bump('stats.customers');

        $this->assertSame('value-2', $this->remember('stats.customers', $calls));
    }

    #[DataProvider('stores')]
    public function test_bump_leaves_other_namespaces_alone(string $store): void
    {
        $this->useStore($store);
        $calls = 0;

        $this->remember('stats.leads', $calls);
        Rememberry::bump('stats.customers');
        $this->remember('stats.leads', $calls);

        $this->assertSame(1, $calls);
    }

    #[DataProvider('stores')]
    public function test_bump_starts_new_entries_for_every_set_of_parts(string $store): void
    {
        $this->useStore($store);
        $calls = 0;

        $this->remember('stats.customers', $calls, ['status' => 'active']);
        $this->remember('stats.customers', $calls, ['status' => 'closed']);
        Rememberry::bump('stats.customers');
        $this->remember('stats.customers', $calls, ['status' => 'active']);
        $this->remember('stats.customers', $calls, ['status' => 'closed']);

        $this->assertSame(4, $calls);
    }

    #[DataProvider('stores')]
    public function test_lost_version_token_does_not_bring_old_entries_back(string $store): void
    {
        $this->useStore($store);
        $calls = 0;

        $this->remember('stats.customers', $calls);
        Cache::store($store)->forget('rememberry:version:stats.customers');
        $after = $this->remember('stats.customers', $calls);

        $this->assertSame('value-2', $after);
    }

    public function test_bump_still_invalidates_while_the_cache_is_off(): void
    {
        // Entries made before the switch was turned off must not come back when it is turned on again.
        $calls = 0;

        $this->remember('stats.customers', $calls);

        config()->set('rememberry.enabled', false);
        Rememberry::bump('stats.customers');
        config()->set('rememberry.enabled', true);

        $this->assertSame('value-2', $this->remember('stats.customers', $calls));
    }
}
