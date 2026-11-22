<?php

declare(strict_types=1);

use App\Domains\Teams\Enums\Permission;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;

it('creates a team and switches to it', function () {
    $user = User::factory()->withPersonalTeam()->create();

    $this->actingAs($user)->post('/teams', ['name' => 'Acme'])->assertRedirect();

    $user->refresh();
    expect($user->currentTeam?->name)->toBe('Acme')
        ->and($user->currentTeam?->personal_team)->toBeFalse()
        ->and($user->roleOn($user->currentTeam))->toBe(TeamRole::Owner)
        ->and($user->teams()->count())->toBe(2);
});

it('requires a team name of at most 80 characters', function () {
    $user = User::factory()->withPersonalTeam()->create();

    $this->actingAs($user)->post('/teams', ['name' => ''])->assertSessionHasErrors('name');
    $this->actingAs($user)->post('/teams', ['name' => str_repeat('a', 81)])->assertSessionHasErrors('name');
});

it('gives a user no permissions on a team they do not belong to', function () {
    $alice = User::factory()->withPersonalTeam()->create();
    $bob = User::factory()->withPersonalTeam()->create();

    expect($alice->roleOn($bob->personalTeam()))->toBeNull()
        ->and($alice->hasPermission($bob->personalTeam(), Permission::ViewResources))->toBeFalse();
});

it('creates super admins only via the factory state', function () {
    expect(User::factory()->create()->is_super_admin)->toBeFalse()
        ->and(User::factory()->superAdmin()->create()->is_super_admin)->toBeTrue();
});
