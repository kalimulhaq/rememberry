<?php

namespace Kalimulhaq\Rememberry\Tests\Feature\QueryCache;

use Illuminate\Support\Facades\DB;
use Kalimulhaq\Rememberry\Tests\Fixtures\Models\Article;
use ReflectionProperty;

/**
 * Covers what keeps a shared entry from reaching a tenant it does not belong to: two connections
 * with the same name and the same database name, but another schema or another server.
 */
class ConnectionIdentityTest extends QueryCacheCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->seedArticles();
    }

    /**
     * Changes one key of the live connection's config, the way a multi-tenant package does.
     *
     * @param  array<string, mixed>  $changes
     */
    private function configure(array $changes): void
    {
        $property = new ReflectionProperty(DB::connection(), 'config');
        $property->setValue(DB::connection(), [...DB::connection()->getConfig(), ...$changes]);
    }

    private function read(): void
    {
        Article::query()->cached()->get();
    }

    public function test_another_search_path_is_another_entry(): void
    {
        $this->configure(['search_path' => 'tenant_a']);
        $this->read();
        $this->read();
        $this->assertSame(1, $this->reads());

        $this->configure(['search_path' => 'tenant_b']);
        $this->read();
        $this->assertSame(2, $this->reads(), 'tenant b does not get tenant a\'s rows');

        $this->configure(['search_path' => 'tenant_a']);
        $this->read();
        $this->assertSame(2, $this->reads(), 'and tenant a still has its own entry');
    }

    public function test_another_schema_is_another_entry(): void
    {
        $this->configure(['schema' => 'one']);
        $this->read();
        $this->configure(['schema' => 'two']);
        $this->read();

        $this->assertSame(2, $this->reads());
    }

    public function test_another_host_or_port_is_another_entry(): void
    {
        $this->configure(['host' => 'db-1']);
        $this->read();
        $this->configure(['host' => 'db-2']);
        $this->read();
        $this->configure(['host' => 'db-2', 'port' => 3307]);
        $this->read();

        $this->assertSame(3, $this->reads());
    }

    public function test_the_primary_of_a_read_write_split_is_part_of_it(): void
    {
        $this->configure(['write' => ['host' => 'primary-1']]);
        $this->read();
        $this->configure(['write' => ['host' => 'primary-2']]);
        $this->read();

        $this->assertSame(2, $this->reads());
    }

    public function test_the_password_is_not_part_of_it(): void
    {
        $this->configure(['password' => 'one']);
        $this->read();
        $this->configure(['password' => 'two']);
        $this->read();

        $this->assertSame(1, $this->reads());
    }

    public function test_a_write_still_invalidates_across_schemas(): void
    {
        $this->configure(['search_path' => 'tenant_a']);
        $this->read();
        $this->configure(['search_path' => 'tenant_b']);
        $this->read();

        Article::create(['title' => 'Fourth']);
        $this->forgetSql();

        $this->configure(['search_path' => 'tenant_a']);
        $this->read();
        $this->configure(['search_path' => 'tenant_b']);
        $this->read();

        $this->assertSame(2, $this->reads(), 'the table namespace is shared, so both are dropped');
    }
}
