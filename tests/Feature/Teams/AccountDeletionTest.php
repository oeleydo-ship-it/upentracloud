<?php

declare(strict_types=1);

use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

function deleteAccount(TestCase $test, User $user): TestResponse
{
    return $test->actingAs($user)->delete('/settings/profile', ['password' => 'password']);
}

it('keeps a team that someone else now owns when its creator deletes their account', function () {
    $alice = User::factory()->withPersonalTeam()->create();
    $acme = Team::factory()->for($alice, 'owner')->create(['name' => 'Acme']);
    $bob = User::factory()->withPersonalTeam()->create();
    $acme->members()->attach($bob->id, ['role' => TeamRole::Owner->value]);
    $acme->members()->detach($alice->id); // Alice left after promoting Bob

    deleteAccount($this, $alice)->assertRedirect('/');

    expect(User::query()->find($alice->id))->toBeNull()
        ->and($acme->fresh())->not->toBeNull()
        ->and($acme->fresh()->owner_id)->toBe($bob->id);
});

it('refuses to delete the account of the only owner of a team with other members', function () {
    $alice = User::factory()->withPersonalTeam()->create();
    $bob = User::factory()->withPersonalTeam()->create();
    $acme = Team::factory()->for($alice, 'owner')->create(['name' => 'Acme']);
    $acme->members()->attach($bob->id, ['role' => TeamRole::Owner->value]);
    $acme->members()->updateExistingPivot($alice->id, ['role' => TeamRole::Admin->value]);

    deleteAccount($this, $bob)
        ->assertSessionHasErrors(['password' => 'You are the only owner of Acme. Make someone else an owner or delete the team first.']);

    expect(User::query()->find($bob->id))->not->toBeNull()
        ->and($bob->roleOn($acme))->toBe(TeamRole::Owner);
});

it('deletes teams where the user is the only member, including their personal team', function () {
    $alice = User::factory()->withPersonalTeam()->create();
    $solo = Team::factory()->for($alice, 'owner')->create();
    $personal = $alice->personalTeam();

    deleteAccount($this, $alice)->assertRedirect('/');

    expect(Team::query()->find($solo->id))->toBeNull()
        ->and(Team::query()->find($personal->id))->toBeNull();
});

it('moves people out of the deleted personal team back to their own', function () {
    $alice = User::factory()->withPersonalTeam()->create();
    $bob = User::factory()->withPersonalTeam()->create();
    $alice->personalTeam()->members()->attach($bob->id, ['role' => TeamRole::Developer->value]);
    $bob->forceFill(['current_team_id' => $alice->personalTeam()->id])->save();

    deleteAccount($this, $alice)->assertRedirect('/');

    expect($bob->fresh()->current_team_id)->toBe($bob->personalTeam()->id);
});
