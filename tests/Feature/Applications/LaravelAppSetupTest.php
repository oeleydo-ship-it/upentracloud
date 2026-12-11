<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Scheduling\Models\Worker;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Models\Team;
use App\Models\User;

function makeLaravelAppOwner(): array
{
    $user = User::factory()->create();
    $team = Team::factory()->create(['owner_id' => $user->id]);
    $user->forceFill(['current_team_id' => $team->id])->save();

    return ['user' => $user, 'team' => $team];
}

it('queues queue, horizon, reverb, and plugins on a laravel app before deployment', function (): void {
    ['user' => $user, 'team' => $team] = makeLaravelAppOwner();
    $server = Server::factory()->for($team)->create(['status' => ServerStatus::Ready]);
    $app = Application::factory()->for($team)->for($server)->create(['type' => AppType::Laravel]);

    $this->actingAs($user)
        ->post("/apps/{$app->ulid}/laravel/service", ['service' => 'queue', 'enabled' => true])
        ->assertRedirect();

    $this->actingAs($user)
        ->post("/apps/{$app->ulid}/laravel/service", ['service' => 'horizon', 'enabled' => true])
        ->assertRedirect();

    $this->actingAs($user)
        ->post("/apps/{$app->ulid}/laravel/service", ['service' => 'reverb', 'enabled' => true])
        ->assertRedirect();

    $this->actingAs($user)
        ->post("/apps/{$app->ulid}/laravel/plugin", ['package' => 'laravel/telescope'])
        ->assertRedirect();

    $this->actingAs($user)
        ->post("/apps/{$app->ulid}/laravel/plugin", ['package' => 'spatie/laravel-backup'])
        ->assertRedirect();

    $app->refresh();
    expect($app->laravel_services['queue'])->toBeTrue()
        ->and($app->laravel_services['horizon'])->toBeTrue()
        ->and($app->laravel_services['reverb'])->toBeTrue()
        ->and($app->laravel_services['reverb_port'])->toBeInt()
        ->and($app->laravel_plugins)->toBe(['laravel/telescope', 'spatie/laravel-backup']);

    $env = $app->production()->variables()->pluck('value', 'key');
    expect($env->get('QUEUE_CONNECTION'))->toBe('redis')
        ->and($env->get('BROADCAST_CONNECTION'))->toBe('reverb')
        ->and($env->get('REVERB_APP_KEY'))->not->toBeNull();

    $rendered = app(ScriptRenderer::class)->render('deploy.install-laravel', [
        'appPath' => $app->path(),
        'release' => $app->path().'/releases/1',
        'laravelPackages' => ['laravel/telescope', 'laravel/horizon', 'laravel/reverb'],
    ]);
    expect($rendered)
        ->toContain('"$PHP_BIN" "$COMPOSER_BIN" require \'laravel/telescope\' --no-interaction')
        ->toContain('"$PHP_BIN" "$COMPOSER_BIN" require \'laravel/horizon\' --no-interaction')
        ->toContain('"$PHP_BIN" "$COMPOSER_BIN" require \'laravel/reverb\' --no-interaction');
});

it('installs and enables laravel services and plugins immediately on a live laravel app', function (): void {
    FakeSshService::install();

    ['user' => $user, 'team' => $team] = makeLaravelAppOwner();
    $server = Server::factory()->for($team)->create(['status' => ServerStatus::Ready]);
    $app = Application::factory()->for($team)->for($server)->create(['type' => AppType::Laravel]);
    Deployment::factory()->for($app)->create([
        'team_id' => $team->id,
        'status' => DeploymentStatus::Completed,
    ]);

    $this->actingAs($user)
        ->post("/apps/{$app->ulid}/laravel/service", ['service' => 'horizon', 'enabled' => true])
        ->assertRedirect();

    $this->actingAs($user)
        ->post("/apps/{$app->ulid}/laravel/plugin", ['package' => 'laravel/pulse'])
        ->assertRedirect();

    expect(Worker::withoutTeamScope()->where('application_id', $app->id)->where('command', 'php8.4 artisan horizon')->exists())->toBeTrue()
        ->and($app->fresh()->laravel_plugins)->toContain('laravel/pulse');

    $this->actingAs($user)
        ->post("/apps/{$app->ulid}/laravel/service", ['service' => 'horizon', 'enabled' => false])
        ->assertRedirect();

    expect(Worker::withoutTeamScope()->where('application_id', $app->id)->where('command', 'php8.4 artisan horizon')->exists())->toBeFalse();
});

it('rejects laravel services and plugins on non-laravel apps or invalid packages', function (): void {
    ['user' => $user, 'team' => $team] = makeLaravelAppOwner();
    $server = Server::factory()->for($team)->create(['status' => ServerStatus::Ready]);
    $app = Application::factory()->for($team)->for($server)->create(['type' => AppType::React]);

    $this->actingAs($user)
        ->post("/apps/{$app->ulid}/laravel/service", ['service' => 'queue', 'enabled' => true])
        ->assertSessionHasErrors('runtime');

    $laravel = Application::factory()->for($team)->for($server)->create(['type' => AppType::Laravel]);
    $this->actingAs($user)
        ->post("/apps/{$laravel->ulid}/laravel/plugin", ['package' => 'not a valid package!'])
        ->assertSessionHasErrors('package');
});
