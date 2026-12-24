<?php

namespace Kalimulhaq\Rememberry\Tests\Unit\Support;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Kalimulhaq\Rememberry\Support\VersionStore;
use PHPUnit\Framework\TestCase;

class VersionStoreTest extends TestCase
{
    private Repository $cache;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cache = new Repository(new ArrayStore);
    }

    private function store(string $prefix = 'rememberry'): VersionStore
    {
        return new VersionStore($this->cache, $prefix);
    }

    public function test_first_read_creates_a_token(): void
    {
        $token = $this->store()->get('stats.customers');

        $this->assertNotSame('', $token);
        $this->assertSame($token, $this->cache->get('rememberry:version:stats.customers'));
    }

    public function test_token_stays_the_same_between_reads(): void
    {
        $store = $this->store();

        $this->assertSame($store->get('stats.customers'), $store->get('stats.customers'));
    }

    public function test_token_is_shared_by_two_instances_on_one_cache(): void
    {
        $this->assertSame($this->store()->get('stats.customers'), $this->store()->get('stats.customers'));
    }

    public function test_each_namespace_has_its_own_token(): void
    {
        $store = $this->store();

        $this->assertNotSame($store->get('stats.customers'), $store->get('stats.leads'));
    }

    public function test_prefix_is_part_of_the_cache_key(): void
    {
        $this->store('custom')->get('stats.customers');

        $this->assertNotNull($this->cache->get('custom:version:stats.customers'));
        $this->assertNull($this->cache->get('rememberry:version:stats.customers'));
    }

    public function test_bump_gives_a_new_token(): void
    {
        $store = $this->store();
        $before = $store->get('stats.customers');

        $store->bump('stats.customers');

        $this->assertNotSame($before, $store->get('stats.customers'));
    }

    public function test_bump_twice_gives_a_new_token_each_time(): void
    {
        $store = $this->store();

        $store->bump('stats.customers');
        $first = $store->get('stats.customers');
        $store->bump('stats.customers');

        $this->assertNotSame($first, $store->get('stats.customers'));
    }

    public function test_bump_of_a_namespace_never_read_creates_its_token(): void
    {
        $store = $this->store();

        $store->bump('stats.customers');

        $this->assertSame($this->cache->get('rememberry:version:stats.customers'), $store->get('stats.customers'));
    }

    public function test_bump_leaves_other_namespaces_alone(): void
    {
        $store = $this->store();
        $other = $store->get('stats.leads');

        $store->bump('stats.customers');

        $this->assertSame($other, $store->get('stats.leads'));
    }

    public function test_a_lost_token_starts_a_new_generation_and_never_reverts(): void
    {
        $store = $this->store();
        $before = $store->get('stats.customers');

        $this->cache->forget('rememberry:version:stats.customers');

        $this->assertNotSame($before, $store->get('stats.customers'));
    }
}
