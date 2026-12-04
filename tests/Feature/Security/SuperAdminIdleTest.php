<?php

declare(strict_types=1);

use App\Models\User;

it('signs a super admin out after 30 idle minutes', function () {
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();

    $this->actingAs($admin)->get('/dashboard')->assertOk();
    $this->travel(31)->minutes();

    $this->get('/dashboard')
        ->assertRedirect('/login')
        ->assertSessionHas('status', 'You were signed out after 30 minutes without activity.');
    $this->assertGuest();
});

it('keeps an active super admin signed in', function () {
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();

    $this->actingAs($admin)->get('/dashboard')->assertOk();
    $this->travel(20)->minutes();
    $this->get('/dashboard')->assertOk();
    $this->travel(20)->minutes();
    $this->get('/dashboard')->assertOk();

    $this->assertAuthenticatedAs($admin);
});

it('leaves regular members alone', function () {
    $user = User::factory()->withPersonalTeam()->create();

    $this->actingAs($user)->get('/dashboard')->assertOk();
    $this->travel(31)->minutes();

    $this->get('/dashboard')->assertOk();
    $this->assertAuthenticatedAs($user);
});

it('answers JSON requests with 401', function () {
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();

    $this->actingAs($admin)->get('/dashboard')->assertOk();
    $this->travel(31)->minutes();

    $this->getJson('/dashboard')->assertUnauthorized();
    $this->assertGuest();
});

it("doesn't count background polling as activity", function () {
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();

    $this->actingAs($admin)->get('/dashboard')->assertOk();
    $this->travel(20)->minutes();
    $this->getJson('/notifications/summary', ['X-Upentra-Background' => '1'])->assertOk();
    $this->travel(20)->minutes();

    $this->get('/dashboard')->assertRedirect('/login');
    $this->assertGuest();
});
