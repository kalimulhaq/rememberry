<?php

namespace Kalimulhaq\Rememberry\Tests\Unit\Support;

use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Auth\Guard;
use Kalimulhaq\Rememberry\Support\AuthKeyScope;
use PHPUnit\Framework\TestCase;

class AuthKeyScopeTest extends TestCase
{
    private function scope(mixed $id): AuthKeyScope
    {
        $guard = $this->createMock(Guard::class);
        $guard->method('id')->willReturn($id);

        $factory = $this->createMock(Factory::class);
        $factory->method('guard')->willReturn($guard);

        return new AuthKeyScope($factory);
    }

    public function test_user_part_is_the_id_of_the_authenticated_user(): void
    {
        $this->assertSame(['u12'], $this->scope(12)->parts(false));
    }

    public function test_string_ids_are_kept(): void
    {
        $this->assertSame(['u9f3a'], $this->scope('9f3a')->parts(false));
    }

    public function test_guest_gets_one_shared_guest_part(): void
    {
        $this->assertSame(['unone'], $this->scope(null)->parts(false));
    }

    public function test_shared_call_has_no_parts(): void
    {
        $this->assertSame([], $this->scope(12)->parts(true));
        $this->assertSame([], $this->scope(null)->parts(true));
    }
}
