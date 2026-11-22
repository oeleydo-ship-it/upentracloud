<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Models\EnvironmentVariable;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Exceptions\StaleDeploymentState;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Domains\Models\Domain;
use App\Domains\SourceControl\Models\SourceControlAccount;
use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

it('encrypts app secrets and never serialises them', function () {
    $app = Application::factory()->create();
    $app->forceFill(['webhook_secret' => 'whsec-plain', 'deploy_key_private' => 'PRIVATE-KEY'])->save();

    $row = (array) DB::table('applications')->where('id', $app->id)->first();
    expect($row['webhook_secret'])->not->toContain('whsec-plain')
        ->and($row['deploy_key_private'])->not->toContain('PRIVATE-KEY')
        ->and($app->fresh()->webhook_secret)->toBe('whsec-plain')
        ->and(json_encode($app->toArray()))->not->toContain('whsec-plain')->not->toContain('PRIVATE-KEY');
});

it('encrypts environment variable values', function () {
    $app = Application::factory()->create();
    $var = EnvironmentVariable::query()->create(['environment_id' => $app->production()->id, 'key' => 'APP_KEY', 'value' => 'base64:secret']);

    expect(DB::table('environment_variables')->value('value'))->not->toContain('base64:secret')
        ->and($var->fresh()->value)->toBe('base64:secret');
});

it('encrypts GitHub tokens', function () {
    $account = SourceControlAccount::query()->create([
        'user_id' => User::factory()->create()->id, 'provider' => 'github', 'provider_user_id' => '1',
        'username' => 'octo', 'token' => 'gho_secret', 'scopes' => 'repo',
    ]);

    expect(DB::table('source_control_accounts')->value('token'))->not->toContain('gho_secret')
        ->and(json_encode($account->toArray()))->not->toContain('gho_secret');
});

it('hides other teams apps and deployments', function () {
    $alice = User::factory()->withPersonalTeam()->create();
    $theirs = Application::factory()->create();
    Deployment::factory()->for($theirs)->create();
    app(CurrentTeam::class)->set($alice->currentTeam);

    expect(Application::query()->count())->toBe(0)
        ->and(Deployment::query()->count())->toBe(0);
});

it('moves deployments through statuses with compare-and-set', function () {
    $deployment = Deployment::factory()->create(['status' => DeploymentStatus::Queued]);
    $stale = Deployment::withoutTeamScope()->findOrFail($deployment->id);

    $deployment->transitionTo(DeploymentStatus::Cloning);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Cloning)
        ->and(fn () => $stale->transitionTo(DeploymentStatus::Cancelled))->toThrow(StaleDeploymentState::class);
});

it('keeps hostnames unique across the platform', function () {
    $app = Application::factory()->create();
    Domain::query()->create(['team_id' => $app->team_id, 'application_id' => $app->id, 'hostname' => 'shop.example.com', 'kind' => 'custom']);

    expect(fn () => Domain::query()->create(['team_id' => $app->team_id, 'application_id' => $app->id, 'hostname' => 'shop.example.com', 'kind' => 'custom']))
        ->toThrow(UniqueConstraintViolationException::class);
});
