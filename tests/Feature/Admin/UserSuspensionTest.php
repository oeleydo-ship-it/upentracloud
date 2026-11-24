<?php

declare(strict_types=1);

use App\Domains\Audit\Models\AuditLog;
use App\Domains\Audit\Models\SecurityEvent;
use App\Domains\Billing\Models\Plan;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;

const SUSPENDED_MESSAGE = 'This account is suspended. Contact support if you think this is a mistake.';

beforeEach(function () {
    $this->admin = User::factory()->withPersonalTeam()->superAdmin()->create();
    $this->user = User::factory()->withPersonalTeam()->create(['name' => 'Mallory']);
    $this->team = Team::query()->findOrFail($this->user->current_team_id);
});

it('shows a user with their teams, plan and recent security events', function () {
    Server::factory()->create(['team_id' => $this->team->id]);
    SecurityEvent::query()->create(['user_id' => $this->user->id, 'type' => 'login.succeeded', 'ip' => '203.0.113.9']);

    $this->actingAs($this->admin)->get("/admin/users/{$this->user->ulid}")->assertInertia(fn (AssertableInertia $page) => $page
        ->component('admin/users/show')
        ->where('user.name', 'Mallory')
        ->where('user.suspended', false)
        ->where('user.teams.0', ['ulid' => $this->team->ulid, 'name' => $this->team->name, 'role' => 'owner', 'owner' => true, 'servers' => 1, 'plan' => 'Free'])
        ->where('user.securityEvents.0.type', 'login.succeeded')
        ->where('user.securityEvents.0.ip', '203.0.113.9')
        ->where('canSuspend', true));
});

it('suspends a user with a reason, revoking their API tokens', function () {
    $this->user->createToken('cli');

    $this->actingAs($this->admin)->post("/admin/users/{$this->user->ulid}/suspend", ['reason' => 'Crypto mining'])
        ->assertRedirect()->assertSessionHasNoErrors();

    $user = $this->user->fresh();
    expect($user->suspended_at)->not->toBeNull()
        ->and($user->suspension_reason)->toBe('Crypto mining')
        ->and($user->isSuspended())->toBeTrue()
        ->and($user->tokens()->count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'admin.user_suspended')->sole()->changes)->toBe(['reason' => 'Crypto mining'])
        ->and(SecurityEvent::query()->where('type', 'account.suspended')->where('user_id', $user->id)->exists())->toBeTrue();

    $this->actingAs($this->admin)->get('/admin/users')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('users.data.0.ulid', $user->ulid)
        ->where('users.data.0.suspended', true));
});

it('requires a reason up to 500 characters', function () {
    $this->actingAs($this->admin)->post("/admin/users/{$this->user->ulid}/suspend", ['reason' => ''])->assertSessionHasErrors('reason');
    $this->actingAs($this->admin)->post("/admin/users/{$this->user->ulid}/suspend", ['reason' => str_repeat('x', 501)])->assertSessionHasErrors('reason');

    expect($this->user->fresh()->suspended_at)->toBeNull();
});

it('refuses to suspend yourself or another super admin', function () {
    $other = User::factory()->superAdmin()->create();

    $this->actingAs($this->admin)->post("/admin/users/{$this->admin->ulid}/suspend", ['reason' => 'x'])
        ->assertSessionHasErrors(['user' => "You can't suspend your own account."]);
    $this->actingAs($this->admin)->post("/admin/users/{$other->ulid}/suspend", ['reason' => 'x'])
        ->assertSessionHasErrors(['user' => 'Remove super admin from this account before suspending it.']);

    expect($this->admin->fresh()->suspended_at)->toBeNull()
        ->and($other->fresh()->suspended_at)->toBeNull();
});

it('refuses sign-in for a suspended account with a clear message', function () {
    $this->user->forceFill(['suspended_at' => now(), 'suspension_reason' => 'Abuse'])->save();

    $this->post('/login', ['email' => $this->user->email, 'password' => 'password'])
        ->assertSessionHasErrors(['email' => SUSPENDED_MESSAGE]);

    $this->assertGuest();
});

it('still says the credentials are wrong for a wrong password', function () {
    $this->user->forceFill(['suspended_at' => now()])->save();

    $this->post('/login', ['email' => $this->user->email, 'password' => 'wrong'])
        ->assertSessionHasErrors(['email' => __('auth.failed')]);
});

it('signs out a suspended user on their next request', function () {
    $this->actingAs($this->user);
    $this->user->forceFill(['suspended_at' => now()])->save();

    $this->get('/dashboard')->assertRedirect('/login')->assertSessionHasErrors(['email' => SUSPENDED_MESSAGE]);

    $this->assertGuest();
});

it('refuses API tokens of a suspended user', function () {
    $this->user->forceFill(['suspended_at' => now()])->save();
    Sanctum::actingAs($this->user);

    $this->getJson('/api/user')->assertForbidden()->assertJson(['message' => SUSPENDED_MESSAGE]);
});

it('unsuspends a user', function () {
    $this->user->forceFill(['suspended_at' => now(), 'suspension_reason' => 'Abuse'])->save();

    $this->actingAs($this->admin)->post("/admin/users/{$this->user->ulid}/unsuspend")->assertRedirect();

    $user = $this->user->fresh();
    expect($user->suspended_at)->toBeNull()
        ->and($user->suspension_reason)->toBeNull()
        ->and(AuditLog::query()->where('action', 'admin.user_unsuspended')->exists())->toBeTrue()
        ->and(SecurityEvent::query()->where('type', 'account.unsuspended')->where('user_id', $user->id)->exists())->toBeTrue();
});

it('never sends secrets on the user page', function () {
    $this->user->forceFill(['two_factor_secret' => encrypt('SECRETSEED123'), 'two_factor_confirmed_at' => now()])->save();
    $stored = (string) $this->user->fresh()->getRawOriginal('two_factor_secret');

    $props = json_encode($this->actingAs($this->admin)->get("/admin/users/{$this->user->ulid}")->viewData('page')['props']);

    expect($props)->not->toContain('SECRETSEED123')
        ->not->toContain($stored)
        ->not->toContain('"password"')
        ->not->toContain('remember_token')
        ->not->toContain('two_factor_secret');
});

it('records suspensions as platform actions, not under the admin team', function () {
    $this->actingAs($this->admin)->post("/admin/users/{$this->user->ulid}/suspend", ['reason' => 'Abuse']);
    $this->actingAs($this->admin)->post("/admin/users/{$this->user->ulid}/unsuspend");

    expect(AuditLog::query()->whereIn('action', ['admin.user_suspended', 'admin.user_unsuspended'])->pluck('team_id')->all())->toBe([null, null]);
});

it('records plan edits and platform settings as platform actions', function () {
    $pro = Plan::query()->where('slug', 'pro')->firstOrFail();
    $this->actingAs($this->admin)->put("/admin/plans/{$pro->ulid}", ['name' => 'Pro', 'is_active' => true]);
    $this->actingAs($this->admin)->put('/admin/settings', ['managed' => false, 'own_provider' => true, 'byo' => true]);

    expect(AuditLog::query()->whereIn('action', ['billing.plan_edited', 'platform.setting_changed'])->whereNotNull('team_id')->count())->toBe(0)
        ->and(AuditLog::query()->whereIn('action', ['billing.plan_edited', 'platform.setting_changed'])->count())->toBeGreaterThan(0);
});

it('sends a suspended user saving a form to the sign-in page with the message', function () {
    $this->actingAs($this->user);
    $this->user->forceFill(['suspended_at' => now()])->save();

    $this->withHeaders(['X-Inertia' => 'true'])->patch('/settings/profile', ['name' => 'X', 'email' => $this->user->email])
        ->assertStatus(303)->assertRedirect('/login')->assertSessionHasErrors(['email' => SUSPENDED_MESSAGE]);
});
