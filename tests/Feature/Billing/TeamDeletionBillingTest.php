<?php

declare(strict_types=1);

use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Actions\DeleteUserAccount;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    confirmedIdentity(); // these tests are about other things than the step-up check
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->team = Team::factory()->create(['owner_id' => $this->owner->id, 'name' => 'Acme']);
    $this->team->members()->syncWithoutDetaching([$this->owner->id => ['role' => 'owner']]);
});

it('refuses to delete a team that still has a subscription', function () {
    onPlan($this->team, 'price_free');

    $this->actingAs($this->owner)->delete("/teams/{$this->team->ulid}")
        ->assertSessionHasErrors(['team' => 'Acme still has a subscription or managed servers. Cancel the subscription in Billing and delete its managed servers first.']);

    expect($this->team->fresh())->not->toBeNull();
});

it('refuses to delete a team that still has managed servers', function () {
    Server::factory()->ready()->create(['team_id' => $this->team->id, 'mode' => ServerMode::Managed]);

    $this->actingAs($this->owner)->delete("/teams/{$this->team->ulid}")->assertSessionHasErrors('team');
    expect($this->team->fresh())->not->toBeNull();
});

it('refuses to delete an account whose personal team is still billed', function () {
    $personal = Team::query()->findOrFail($this->owner->current_team_id);
    onPlan($personal, 'price_free');

    expect(fn () => app(DeleteUserAccount::class)->handle($this->owner))
        ->toThrow(ValidationException::class, 'still has a subscription or managed servers');
    expect($this->owner->fresh())->not->toBeNull();
});

it('still deletes teams with nothing billed', function () {
    $this->actingAs($this->owner)->delete("/teams/{$this->team->ulid}")->assertRedirect();

    expect($this->team->fresh())->toBeNull();
});
