<?php

namespace Kalimulhaq\Rememberry\Tests\Unit\Support;

use Kalimulhaq\Rememberry\Support\QueryNamespaces;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers the names of the namespaces the model query cache uses.
 */
class QueryNamespacesTest extends TestCase
{
    public function test_the_root_namespace(): void
    {
        $this->assertSame('queries', QueryNamespaces::ROOT);
    }

    public function test_a_table_namespace_holds_the_connection_the_database_and_the_table(): void
    {
        $this->assertSame('queries.mysql.shop.orders', QueryNamespaces::table('mysql', 'shop', 'orders'));
    }

    public function test_the_table_name_is_lower_case_without_schema_or_quotes(): void
    {
        $this->assertSame('queries.pgsql.shop.orders', QueryNamespaces::table('pgsql', 'shop', 'public.Orders'));
        $this->assertSame('queries.pgsql.shop.orders', QueryNamespaces::table('pgsql', 'shop', '"public"."orders"'));
        $this->assertSame('queries.sqlsrv.shop.orders', QueryNamespaces::table('sqlsrv', 'shop', '[dbo].[Orders]'));
        $this->assertSame('queries.mysql.shop.orders', QueryNamespaces::table('mysql', 'shop', '`orders`'));
    }

    public function test_the_name_a_query_uses_and_the_name_a_write_shows_are_the_same(): void
    {
        $this->assertSame(
            QueryNamespaces::table('mysql', 'shop', 'app_'.'orders'),
            QueryNamespaces::table('mysql', 'shop', '`app_orders`'),
        );
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function databases(): array
    {
        return [
            'memory' => [':memory:', '_memory_'],
            'a file path' => ['/var/data/my app/db.sqlite', '_var_data_my_app_db_sqlite'],
            'plain' => ['shop-db_2', 'shop-db_2'],
        ];
    }

    #[DataProvider('databases')]
    public function test_a_segment_keeps_only_safe_characters(string $database, string $segment): void
    {
        $this->assertSame('queries.c.'.$segment.'.t', QueryNamespaces::table('c', $database, 't'));
    }

    public function test_a_dot_in_a_connection_name_cannot_make_a_new_segment(): void
    {
        $this->assertSame('queries.a_b.d.t', QueryNamespaces::table('a.b', 'd', 't'));
    }

    public function test_different_connections_and_databases_have_different_namespaces(): void
    {
        $this->assertNotSame(QueryNamespaces::table('a', 'd', 't'), QueryNamespaces::table('b', 'd', 't'));
        $this->assertNotSame(QueryNamespaces::table('a', 'd', 't'), QueryNamespaces::table('a', 'e', 't'));
    }

    public function test_name_strips_the_decoration_of_a_table_name(): void
    {
        $this->assertSame('users', QueryNamespaces::name(' `Dbo`.`Users` '));
        $this->assertSame('users', QueryNamespaces::name('users'));
    }
}
