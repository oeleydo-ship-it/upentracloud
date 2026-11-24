<?php

declare(strict_types=1);

use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->admin = User::factory()->withPersonalTeam()->superAdmin()->create(['created_at' => '2026-01-01 00:00:00']);
});

it('keeps every admin directory page for super admins only', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $target = User::factory()->create();

    foreach (['/admin/users', "/admin/users/{$target->ulid}", '/admin/servers', '/admin/deployments', '/admin/subscriptions', '/admin/logs', '/admin/health'] as $url) {
        $this->actingAs($user)->get($url)->assertForbidden();
    }
    $this->actingAs($user)->post("/admin/users/{$target->ulid}/suspend", ['reason' => 'x'])->assertForbidden();
    $this->actingAs($user)->post("/admin/users/{$target->ulid}/unsuspend")->assertForbidden();

    expect($target->fresh()->suspended_at)->toBeNull();
})->todo();

it('lists users newest first with their team count, 50 per page', function () {
    foreach (range(1, 51) as $i) {
        User::factory()->create(['created_at' => Date::parse('2026-02-01')->addMinutes($i)]);
    }
    $newest = User::query()->latest('created_at')->firstOrFail();
    $member = User::query()->whereKeyNot($this->admin->id)->oldest('created_at')->firstOrFail();
    Team::query()->findOrFail($this->admin->current_team_id)->members()->syncWithoutDetaching([$member->id => ['role' => 'developer']]);

    $this->actingAs($this->admin)->get('/admin/users')->assertInertia(fn (AssertableInertia $page) => $page
        ->component('admin/users/index')
        ->has('users.data', 50)
        ->where('users.meta', ['page' => 1, 'lastPage' => 2, 'total' => 52])
        ->where('users.data.0.ulid', $newest->ulid));

    $this->actingAs($this->admin)->get('/admin/users?page=2')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('users.data', 2)
        ->where('users.data.0.ulid', $member->ulid)
        ->where('users.data.0.teams', 1)
        ->where('users.data.1.ulid', $this->admin->ulid)
        ->where('users.data.1.superAdmin', true));
});

it('searches users by name or email, treating % and _ literally', function () {
    $underscore = User::factory()->create(['email' => 'ana_b@x.test']);
    User::factory()->create(['email' => 'anaXb@x.test']);
    $percent = User::factory()->create(['email' => '100%@x.test']);

    $this->actingAs($this->admin)->get('/admin/users?q=ana_b')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('users.data', 1)
        ->where('users.data.0.ulid', $underscore->ulid)
        ->where('filters.q', 'ana_b'));

    $this->actingAs($this->admin)->get('/admin/users?q=%25')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('users.data', 1)
        ->where('users.data.0.ulid', $percent->ulid));
});

it('never sends password or two-factor secrets in user rows', function () {
    $user = User::factory()->create();
    $user->forceFill(['two_factor_secret' => encrypt('SECRETSEED123'), 'two_factor_confirmed_at' => now()])->save();
    $stored = (string) $user->getRawOriginal('two_factor_secret');

    $response = $this->actingAs($this->admin)->get('/admin/users');
    $props = json_encode($response->viewData('page')['props']);

    expect($props)->not->toContain('SECRETSEED123')
        ->not->toContain($stored)
        ->not->toContain('"password"')
        ->not->toContain('two_factor_secret');
    $response->assertInertia(fn (AssertableInertia $page) => $page->where('users.data.0.twoFactor', true));
});
