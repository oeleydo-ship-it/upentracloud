<?php

declare(strict_types=1);

use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;

it('creates a personal team on registration', function () {
    $this->post('/register', [
        'name' => 'Ada Lovelace',
        'email' => 'ada@example.com',
        'password' => 'password-123!',
        'password_confirmation' => 'password-123!',
    ])->assertSessionHasNoErrors();

    $user = User::query()->where('email', 'ada@example.com')->firstOrFail();

    expect($user->currentTeam?->name)->toBe("Ada's team")
        ->and($user->currentTeam?->personal_team)->toBeTrue()
        ->and($user->currentTeam?->owner_id)->toBe($user->id)
        ->and($user->roleOn($user->currentTeam))->toBe(TeamRole::Owner)
        ->and($user->personalTeam()->is($user->currentTeam))->toBeTrue();
});
