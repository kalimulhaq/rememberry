<?php

namespace Kalimulhaq\Rememberry\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Kalimulhaq\Rememberry\Contracts\KeyScope;
use Kalimulhaq\Rememberry\Support\Facades\Rememberry;
use Kalimulhaq\Rememberry\Tests\Fixtures\Scopes\TenantKeyScope;
use Kalimulhaq\Rememberry\Tests\TestCase;

/**
 * Covers who a cached result belongs to: the default user scope, the shared option and a custom scope.
 */
class KeyScopeTest extends TestCase
{
    private function remember(int &$calls, bool $shared = false): string
    {
        return Rememberry::remember('stats.customers', ['a' => 1], function () use (&$calls) {
            $calls++;

            return 'value-'.$calls;
        }, shared: $shared);
    }

    private function actAs(int $id): void
    {
        $this->actingAs(new GenericUser(['id' => $id]));
    }

    private function actAsGuest(): void
    {
        $this->app['auth']->forgetGuards();
    }

    // ── default scope: the user ──────────────────────────────────────────────

    public function test_each_user_has_their_own_entry(): void
    {
        $calls = 0;

        $this->actAs(1);
        $one = $this->remember($calls);
        $this->actAs(2);
        $two = $this->remember($calls);

        $this->assertSame('value-1', $one);
        $this->assertSame('value-2', $two);
    }

    public function test_one_user_gets_the_same_entry_on_every_call(): void
    {
        $calls = 0;

        $this->actAs(1);
        $this->remember($calls);
        $this->actAs(2);
        $this->remember($calls);
        $this->actAs(1);
        $again = $this->remember($calls);

        $this->assertSame('value-1', $again);
        $this->assertSame(2, $calls);
    }

    public function test_equal_ids_on_two_guards_do_not_share_an_entry(): void
    {
        config()->set('auth.guards.portal', ['driver' => 'session', 'provider' => 'users']);
        $calls = 0;

        $this->actingAs(new GenericUser(['id' => 1]), 'web');
        $web = $this->remember($calls);
        $this->actingAs(new GenericUser(['id' => 1]), 'portal');
        $portal = $this->remember($calls);
        $this->actingAs(new GenericUser(['id' => 1]), 'web');
        $webAgain = $this->remember($calls);

        $this->assertSame('value-1', $web);
        $this->assertSame('value-2', $portal);
        $this->assertSame('value-1', $webAgain);
        $this->assertSame(2, $calls);
    }

    public function test_guest_and_user_do_not_share_an_entry(): void
    {
        $calls = 0;

        $guest = $this->remember($calls);
        $this->actAs(1);
        $user = $this->remember($calls);

        $this->assertSame('value-1', $guest);
        $this->assertSame('value-2', $user);
    }

    public function test_guests_share_one_entry(): void
    {
        $calls = 0;

        $this->remember($calls);
        $this->actAs(1);
        $this->actAsGuest();
        $again = $this->remember($calls);

        $this->assertSame('value-1', $again);
        $this->assertSame(1, $calls);
    }

    // ── shared ───────────────────────────────────────────────────────────────

    public function test_shared_call_gives_every_user_the_same_entry(): void
    {
        $calls = 0;

        $this->actAs(1);
        $one = $this->remember($calls, shared: true);
        $this->actAs(2);
        $two = $this->remember($calls, shared: true);
        $this->actAsGuest();
        $guest = $this->remember($calls, shared: true);

        $this->assertSame('value-1', $one);
        $this->assertSame('value-1', $two);
        $this->assertSame('value-1', $guest);
        $this->assertSame(1, $calls);
    }

    public function test_shared_and_per_user_entries_are_separate(): void
    {
        $calls = 0;

        $this->actAs(1);
        $shared = $this->remember($calls, shared: true);
        $perUser = $this->remember($calls);

        $this->assertSame('value-1', $shared);
        $this->assertSame('value-2', $perUser);
    }

    // ── custom scope ─────────────────────────────────────────────────────────

    public function test_custom_scope_class_is_used(): void
    {
        config()->set('rememberry.scope', TenantKeyScope::class);
        $calls = 0;

        config()->set('tests.tenant', 1);
        $first = $this->remember($calls);
        config()->set('tests.tenant', 2);
        $second = $this->remember($calls);
        config()->set('tests.tenant', 1);
        $firstAgain = $this->remember($calls);

        $this->assertSame('value-1', $first);
        $this->assertSame('value-2', $second);
        $this->assertSame('value-1', $firstAgain);
    }

    public function test_custom_scope_replaces_the_user_part(): void
    {
        config()->set('rememberry.scope', TenantKeyScope::class);
        config()->set('tests.tenant', 1);
        $calls = 0;

        $this->actAs(1);
        $this->remember($calls);
        $this->actAs(2);
        $second = $this->remember($calls);

        $this->assertSame('value-1', $second, 'both users are in the same tenant');
    }

    public function test_scope_is_resolved_again_on_every_call(): void
    {
        $this->assertInstanceOf(KeyScope::class, app(KeyScope::class));

        config()->set('rememberry.scope', TenantKeyScope::class);

        $this->assertInstanceOf(TenantKeyScope::class, app(KeyScope::class));
    }
}
