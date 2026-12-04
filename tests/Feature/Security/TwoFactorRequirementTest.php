<?php

declare(strict_types=1);

use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Http\Middleware\RequireTeamTwoFactor;
use App\Models\User;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    config(['install.assume_installed' => true]);
});

describe('super admins', function () {
    it('sends a super admin without 2FA or a passkey to security settings', function () {
        $admin = User::factory()->create(['is_super_admin' => true]);

        $this->actingAs($admin)->get('/admin/settings')
            ->assertRedirect(route('security.edit'));

        $this->actingAs($admin)->getJson('/admin/settings')
            ->assertForbidden()->assertJsonPath('message', EnsureSuperAdmin::SECOND_FACTOR_MESSAGE);

        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])->get(route('security.edit'))->assertOk();
    });

    it('lets a super admin with confirmed 2FA in', function () {
        $admin = User::factory()->superAdmin()->create();
        $this->actingAs($admin)->get('/admin/settings')->assertOk();

        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])->get(route('security.edit'))
            ->assertInertia(fn ($page) => $page->where('secondFactorRequired', null));
    });

    it('does not count 2FA that was started but never confirmed', function () {
        $admin = User::factory()->withTwoFactor()->create(['is_super_admin' => true, 'two_factor_confirmed_at' => null]);

        $this->actingAs($admin)->get('/admin/settings')->assertRedirect(route('security.edit'));
    });

    it('lets a super admin with a passkey in', function () {
        $admin = User::factory()->create(['is_super_admin' => true]);
        DB::table('passkeys')->insert([
            'user_id' => $admin->id, 'name' => 'Laptop', 'credential_id' => 'cred-1', 'credential' => '{}',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($admin)->get('/admin/settings')->assertOk();
    });

    it('still refuses users who are not super admins', function () {
        $this->actingAs(User::factory()->withTwoFactor()->create())
            ->get('/admin/settings')->assertForbidden();
    });
});

describe('teams that require 2FA', function () {
    beforeEach(function () {
        $this->owner = User::factory()->withTwoFactor()->withPersonalTeam()->create();
        $this->team = Team::query()->findOrFail($this->owner->current_team_id);
        $this->member = User::factory()->create(['current_team_id' => $this->team->id]);
        $this->team->members()->attach($this->member, ['role' => TeamRole::Developer->value]);
    });

    it('lets an owner with 2FA turn it on, and records it', function () {
        $this->actingAs($this->owner)->put(route('teams.two-factor.update', $this->team->ulid), ['required' => true])
            ->assertSessionHasNoErrors()->assertRedirect();

        expect($this->team->fresh()->require_two_factor)->toBeTrue();
        $this->assertDatabaseHas('audit_logs', ['team_id' => $this->team->id, 'action' => 'team.two_factor_required']);

        $this->actingAs($this->owner)->put(route('teams.two-factor.update', $this->team->ulid), ['required' => false]);
        expect($this->team->fresh()->require_two_factor)->toBeFalse();
    });

    it('stops an owner without 2FA from locking themselves out', function () {
        $this->owner->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();

        $this->actingAs($this->owner)->put(route('teams.two-factor.update', $this->team->ulid), ['required' => true])
            ->assertSessionHasErrors('required');

        expect($this->team->fresh()->require_two_factor)->toBeFalse();
    });

    it('does not let members below admin change it', function () {
        $this->actingAs($this->member)->put(route('teams.two-factor.update', $this->team->ulid), ['required' => false])
            ->assertForbidden();
    });

    it('sends members without a second factor to set one up, and leaves their account settings open', function () {
        $this->team->forceFill(['require_two_factor' => true])->save();

        $this->actingAs($this->member)->get(route('dashboard'))->assertRedirect(route('security.edit'));
        $this->actingAs($this->member)->getJson(route('inbox.summary'))
            ->assertForbidden()->assertJsonPath('message', RequireTeamTwoFactor::MESSAGE);

        $this->actingAs($this->member)->withSession(['auth.password_confirmed_at' => time()])->get(route('security.edit'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('secondFactorRequired', RequireTeamTwoFactor::MESSAGE));
        $this->actingAs($this->member)->get(route('profile.edit'))->assertOk();

        // The owner, who has 2FA, is unaffected.
        $this->actingAs($this->owner)->get(route('dashboard'))->assertOk();

        // Once the member sets up 2FA, the team opens up.
        $this->member->forceFill(['two_factor_secret' => encrypt('s'), 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($this->member)->get(route('dashboard'))->assertOk();
    });

    it('applies to API tokens too', function () {
        $this->team->forceFill(['require_two_factor' => true])->save();
        $token = $this->member->createToken('cli', ['read'])->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/servers')->assertForbidden();
    });

    it('leaves members alone when the team does not require it', function () {
        $this->actingAs($this->member)->get(route('dashboard'))->assertOk();
    });
});
