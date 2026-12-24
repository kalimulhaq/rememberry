<?php

namespace Kalimulhaq\Rememberry\Tests\Unit\Support;

use Illuminate\Config\Repository;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Auth\Guard;
use Kalimulhaq\Rememberry\Support\AuthKeyScope;
use PHPUnit\Framework\TestCase;

class AuthKeyScopeTest extends TestCase
{
    private function scope(mixed $id, string $guardName = 'web'): AuthKeyScope
    {
        $guard = $this->createMock(Guard::class);
        $guard->method('id')->willReturn($id);

        $factory = $this->createMock(Factory::class);
        $factory->method('guard')->willReturn($guard);

        return new AuthKeyScope($factory, new Repository(['auth' => ['defaults' => ['guard' => $guardName]]]));
    }

    public function test_parts_are_the_default_guard_and_the_id_of_the_authenticated_user(): void
    {
        $this->assertSame(['gweb', 'u12'], $this->scope(12)->parts(false));
    }

    public function test_string_ids_are_kept(): void
    {
        $this->assertSame(['gweb', 'u9f3a'], $this->scope('9f3a')->parts(false));
    }

    public function test_the_same_id_on_two_guards_gives_different_parts(): void
    {
        $this->assertSame(['gportal', 'u12'], $this->scope(12, 'portal')->parts(false));
        $this->assertNotSame($this->scope(12, 'web')->parts(false), $this->scope(12, 'portal')->parts(false));
    }

    public function test_guest_gets_one_guest_part_on_every_guard(): void
    {
        $this->assertSame(['guest'], $this->scope(null)->parts(false));
        $this->assertSame(['guest'], $this->scope(null, 'portal')->parts(false));
    }

    public function test_shared_call_has_no_parts(): void
    {
        $this->assertSame([], $this->scope(12)->parts(true));
        $this->assertSame([], $this->scope(null)->parts(true));
    }
}
