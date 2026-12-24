<?php

namespace Kalimulhaq\Rememberry\Tests\Unit\Support;

use Kalimulhaq\Rememberry\Support\WriteStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers reading the written tables out of SQL, with the quoting of each database.
 */
class WriteStatementTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function statements(): array
    {
        return [
            // insert and replace
            'mysql insert' => ['insert into `users` (`name`) values (?)', ['users']],
            'mysql insert ignore' => ['insert ignore into `users` (`name`) values (?)', ['users']],
            'mysql insert low priority' => ['insert low_priority into users (name) values (?)', ['users']],
            'mysql replace' => ['replace into `users` (`id`) values (1)', ['users']],
            'mysql replace set' => ['replace into users set a = 1', ['users']],
            'mysql on duplicate key' => ['insert into `users` (`id`) values (1) on duplicate key update `a` = values(`a`)', ['users']],
            'pgsql insert' => ['insert into "users" ("name") values ($1) returning "id"', ['users']],
            'pgsql schema' => ['insert into "public"."users" ("name") values ($1)', ['users']],
            'pgsql on conflict' => ['insert into "users" ("id") values ($1) on conflict ("id") do update set "a" = excluded."a"', ['users']],
            'sqlite insert or replace' => ['insert or replace into "users" ("id") values (?)', ['users']],
            'sqlite insert or ignore' => ['insert or ignore into main.users (id) values (?)', ['users']],
            'sqlserver insert' => ['insert into [dbo].[users] ([name]) values (?)', ['users']],
            'sqlserver three part name' => ['insert into [db].[dbo].[users] ([name]) values (?)', ['users']],
            'sqlserver empty schema' => ['insert into db..users (name) values (?)', ['users']],
            'insert select reads another table' => ['insert into `a` (`x`) select `x` from `b` where `y` = 1', ['a']],
            'insert with default values' => ['insert into users default values', ['users']],
            'upper case and a comment' => ['/* app */ INSERT INTO `Users` (a) VALUES (1)', ['users']],
            'line comment first' => ["-- note\ninsert into users (a) values (1)", ['users']],
            'quote inside a value' => ["insert into t (a) values ('it''s; update z set')", ['t']],
            'backslash quote in a value' => ["insert into t (a) values ('it\\'s update z')", ['t']],

            // update
            'update' => ['update `users` set `name` = ? where `id` = ?', ['users']],
            'update with alias' => ['update users u set u.name = ? where u.id = ?', ['users']],
            'update ignore' => ['update ignore users set a = 1', ['users']],
            'update only' => ['update only "users" set a = 1', ['users']],
            'mysql multi table update' => ['update users u join posts p on p.user_id = u.id set u.x = 1', ['users', 'posts']],
            'mysql comma update' => ['update a, b set a.x = b.y', ['a', 'b']],
            'pgsql update from' => ['update "t" set "x" = 1 from "u" where "u"."id" = "t"."id"', ['t', 'u']],
            'sqlserver update from join' => ['update [dbo].[t] set [x] = 1 from [dbo].[t] inner join [dbo].[u] on 1 = 1', ['t', 'u']],
            'update with a sub select that only reads' => ['update posts set views = 1 where user_id in (select id from users)', ['posts']],
            'update set from a sub select' => ['update posts set total = (select count(*) from comments) where id = 1', ['posts']],

            // delete
            'delete' => ['delete from `users` where `id` = ?', ['users']],
            'delete with a sub select that only reads' => ['delete from `users` where `id` in (select user_id from posts)', ['users']],
            'delete using' => ['delete from t using u where t.id = u.id', ['t', 'u']],
            'mysql multi table delete' => ['delete a, b from a inner join b on a.id = b.id where a.x = 1', ['a', 'b']],
            'sqlite sequence' => ['delete from "sqlite_sequence" where "name" = ?', ['sqlite_sequence']],

            // truncate, merge and schema changes
            'truncate' => ['truncate table `users`', ['users']],
            'truncate without table' => ['truncate users', ['users']],
            'pgsql truncate many' => ['truncate "a", "b" restart identity cascade', ['a', 'b']],
            'merge' => ['merge into t using s on t.id = s.id when matched then update set a = 1', ['t']],
            'alter table' => ['alter table `users` add column x int', ['users']],
            'alter table rename' => ['alter table a rename to b', ['a', 'b']],
            'alter table rename column' => ['alter table a rename column x to y', ['a']],
            'drop table' => ['drop table `users`', ['users']],
            'drop table many' => ['drop table if exists `a`, `b`', ['a', 'b']],
            'create table' => ['create table if not exists foo (id int)', ['foo']],
            'create temporary table' => ['create temporary table foo (id int)', ['foo']],
            'create table like' => ['create table a like b', ['a']],
            'rename table' => ['rename table a to b, c to d', ['a', 'b', 'c', 'd']],

            // modifiers before the table
            'pgsql delete from only' => ['delete from only "t" where x = 1', ['t']],
            'pgsql delete from only many' => ['delete from only a, only b where 1 = 1', ['a', 'b']],
            'sqlserver delete top' => ['delete top (10) from t', ['t']],
            'sqlserver insert top' => ['insert top (5) into t select 1', ['t']],
            'sqlserver update top' => ['update top (10) t set a = 1', ['t']],
            'sqlserver update top percent' => ['update top (10) percent t set a = 1', ['t']],
            'sqlserver insert top without parentheses' => ['insert top 5 into t select 1', ['t']],
            'a table named top' => ['insert into top (a) values (1)', ['top']],

            // more than one statement in one text
            'two inserts' => ['insert into a values (1); insert into b values (2)', ['a', 'b']],
            'begin update commit' => ['begin; update a set x = 1; commit', ['a']],
            'a read then a write' => ['select 1; delete from b', ['b']],
            'a semicolon in a string does not cut' => ["insert into a (x) values ('1; delete from z'); update b set y = 1", ['a', 'b']],
            'a semicolon in a comment does not cut' => ['update a set x = 1 /* ; delete from z */', ['a']],
            'a trailing semicolon' => ['update a set x = 1;', ['a']],
            'two writes to one table' => ['update a set x = 1; update a set y = 2', ['a']],

            // a with list in front
            'with then insert' => ['with x as (select 1) insert into t select * from x', ['t']],
            'with then update' => ['with x as (select 1 as a) update t set a = (select a from x)', ['t']],
            'with then delete' => ['with recursive x as (select 1 union all select n + 1 from x) delete from t where id in (select * from x)', ['t']],
            'two with entries' => ['with a as (select 1), b as (select 2) insert into t select * from a', ['t']],
        ];
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('statements')]
    public function test_it_finds_the_written_tables(string $sql, array $expected): void
    {
        $this->assertEqualsCanonicalizing($expected, WriteStatement::tables($sql));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function reads(): array
    {
        return [
            'select' => ['select * from `users`'],
            'select with a sub select' => ['select * from users where id in (select user_id from posts)'],
            'select for update' => ['select * from users where id = 1 for update'],
            'select with update in a name' => ['select updated_at, deleted_at from users'],
            'select exists' => ['select exists(select * from `users`) as `exists`'],
            'with then select' => ['with x as (select 1) select * from x'],
            'pragma' => ['PRAGMA foreign_keys = ON'],
            'begin' => ['begin'],
            'commit' => ['commit'],
            'savepoint' => ['savepoint trans2'],
            'release savepoint' => ['release savepoint trans2'],
            'set' => ['set names utf8mb4'],
            'show' => ['show tables'],
            'create index' => ['create index idx on foo (a)'],
            'drop index' => ['drop index idx'],
            'empty' => [''],
            'only a comment' => ['/* nothing */'],
        ];
    }

    #[DataProvider('reads')]
    public function test_a_statement_that_writes_nothing_gives_no_tables(string $sql): void
    {
        $this->assertSame([], WriteStatement::tables($sql));
    }

    public function test_a_name_is_returned_without_quotes_schema_and_case(): void
    {
        $this->assertSame(['orders'], WriteStatement::tables('INSERT INTO "Shop"."Orders" (a) VALUES (1)'));
        $this->assertSame(['orders'], WriteStatement::tables('insert into [Shop].[dbo].[Orders] (a) values (1)'));
    }

    public function test_the_same_table_is_listed_once(): void
    {
        $this->assertSame(['t'], WriteStatement::tables('update t set a = 1 from t join t as t2 on 1 = 1'));
    }
}
