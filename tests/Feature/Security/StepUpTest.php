<?php

declare(strict_types=1);

use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\TerminalSession;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;

beforeEach(function () {
    Queue::fake();
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->server = Server::factory()->ready()->create(['team_id' => $this->owner->current_team_id]);
});

function openTerminal(Server $server): TestResponse
{
    return test()->postJson("/servers/{$server->ulid}/terminal-sessions", ['cols' => 80, 'rows' => 24]);
}

it('asks to confirm before opening a terminal', function () {
    $this->actingAs($this->owner);

    openTerminal($this->server)
        ->assertStatus(423)
        ->assertExactJson(['error' => "Confirm it's you to continue.", 'confirm' => true]);

    expect(TerminalSession::withoutTeamScope()->exists())->toBeFalse();
});

it('opens the terminal right after confirming the password', function () {
    $this->actingAs($this->owner);

    $this->postJson('/user/confirm-identity', ['password' => 'password'])->assertNoContent();
    openTerminal($this->server)->assertCreated();
});

it('accepts a 2FA code instead of a password', function () {
    $google = app(Google2FA::class);
    $secret = $google->generateSecretKey();
    $this->owner->forceFill(['two_factor_secret' => encrypt($secret), 'two_factor_confirmed_at' => now()])->save();
    $this->actingAs($this->owner);

    $this->postJson('/user/confirm-identity', ['code' => $google->getCurrentOtp($secret)])->assertNoContent();
    openTerminal($this->server)->assertCreated();
});

it('refuses a code from a user without 2FA', function () {
    $this->actingAs($this->owner);

    $this->postJson('/user/confirm-identity', ['code' => '123456'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['code' => "That code isn't right."]);
});

it('asks again after 15 minutes', function () {
    $this->actingAs($this->owner);
    $this->postJson('/user/confirm-identity', ['password' => 'password'])->assertNoContent();

    $this->travel(16)->minutes();

    openTerminal($this->server)->assertStatus(423);
});

it('refuses a wrong password and is throttled', function () {
    $this->actingAs($this->owner);

    foreach (range(1, 6) as $attempt) {
        $this->postJson('/user/confirm-identity', ['password' => 'wrong'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password' => "That password isn't right."]);
    }

    $this->postJson('/user/confirm-identity', ['password' => 'password'])->assertTooManyRequests();
});

it('asks before destroying a server from the panel', function () {
    $this->actingAs($this->owner)
        ->from("/servers/{$this->server->ulid}")
        ->delete("/servers/{$this->server->ulid}", ['confirm' => $this->server->name], ['X-Inertia' => 'true'])
        ->assertRedirect("/servers/{$this->server->ulid}")
        ->assertSessionHasErrors(['confirm_identity' => "Confirm it's you to continue."]);

    expect($this->server->fresh())->not->toBeNull();
});

it('protects every root-level route', function (string $name) {
    expect(Route::getRoutes()->getByName($name)?->gatherMiddleware())->toContain('step-up');
})->with([
    'terminal-sessions.store', 'servers.tools.terminal', 'servers.console', 'apps.console',
    'servers.tools.files.write', 'servers.tools.files.upload', 'servers.tools.files.move',
    'servers.tools.files.delete', 'servers.tools.files.directory', 'servers.destroy', 'apps.destroy',
    'servers.databases.destroy', 'teams.destroy', 'teams.providers.destroy',
    'servers.cron-jobs.store', 'servers.cron-jobs.update', 'servers.workers.store', 'servers.workers.update',
]);
