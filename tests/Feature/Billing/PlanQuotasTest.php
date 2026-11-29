<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Backups\Models\BackupDestination;
use App\Domains\Backups\Models\BackupSchedule;
use App\Domains\Billing\Models\Plan;
use App\Domains\Billing\Services\PlanLimitGuard;
use App\Domains\Databases\Actions\CreateDatabase;
use App\Domains\Databases\Enums\DatabaseEngine;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Domains\Actions\AddDomain;
use App\Domains\Domains\Models\Domain;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    FakeSshService::install();
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->team = Team::query()->findOrFail($this->owner->current_team_id);
    $this->server = Server::factory()->ready()->create(['team_id' => $this->team->id]);
});

function planError(callable $action, string $key = 'plan'): ?string
{
    try {
        $action();
    } catch (ValidationException $e) {
        return $e->errors()[$key][0] ?? null;
    }

    return null;
}

it('refuses a database beyond the plan quota', function () {
    DatabaseInstance::factory()->count(2)->create(['server_id' => $this->server->id, 'team_id' => $this->team->id]);

    expect(planError(fn () => app(CreateDatabase::class)->handle($this->server, 'shop', DatabaseEngine::MySql)))
        ->toBe('Your Free plan includes 2 databases. Upgrade to add more.')
        ->and(DatabaseInstance::withoutTeamScope()->where('team_id', $this->team->id)->count())->toBe(2);
});

it('lets deploy-time provisioning go past the database quota', function () {
    DatabaseInstance::factory()->count(2)->create(['server_id' => $this->server->id, 'team_id' => $this->team->id]);

    app(CreateDatabase::class)->handle($this->server, 'shop', DatabaseEngine::MySql, enforcePlan: false);

    expect(DatabaseInstance::withoutTeamScope()->where('team_id', $this->team->id)->count())->toBe(3);
});

it('refuses a custom domain beyond the plan quota, counted across the team', function () {
    $first = Application::factory()->create(['team_id' => $this->team->id, 'server_id' => $this->server->id]);
    $second = Application::factory()->create(['team_id' => $this->team->id, 'server_id' => $this->server->id]);
    app(AddDomain::class)->handle($first, 'a.example.com');
    app(AddDomain::class)->handle($second, 'b.example.com');

    expect(planError(fn () => app(AddDomain::class)->handle($second, 'c.example.com')))
        ->toBe('Your Free plan includes 2 custom domains. Upgrade to add more.')
        ->and(Domain::withoutTeamScope()->where('team_id', $this->team->id)->where('kind', 'custom')->count())->toBe(2);
});

it('refuses a backup schedule beyond the plan quota', function () {
    $destination = BackupDestination::withoutTeamScope()->create([
        'team_id' => $this->team->id, 'name' => 'S3', 'driver' => 's3', 'bucket' => 'b', 'region' => 'us-east-1', 'credentials' => ['key' => 'k', 'secret' => 's'],
    ]);
    $post = fn () => $this->actingAs($this->owner)->post('/backups/schedules', [
        'destination_ulid' => $destination->ulid, 'server_ulid' => $this->server->ulid, 'frequency' => 'daily', 'retention_days' => 7,
    ]);

    $post()->assertSessionHasNoErrors();
    $post()->assertSessionHasErrors(['plan' => 'Your Free plan includes 1 backup schedule. Upgrade to add more.']);

    expect(BackupSchedule::withoutTeamScope()->where('team_id', $this->team->id)->count())->toBe(1);
});

it('flags a quota as nearing from 80 percent', function () {
    Plan::query()->where('slug', 'free')->update(['max_databases' => 5]);
    $guard = app(PlanLimitGuard::class);

    DatabaseInstance::factory()->count(3)->create(['server_id' => $this->server->id, 'team_id' => $this->team->id]);
    expect($guard->quota($this->team, 'databases'))->toMatchArray(['used' => 3, 'limit' => 5, 'nearing' => false, 'reached' => false]);

    DatabaseInstance::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->team->id]);
    expect($guard->quota($this->team, 'databases'))->toMatchArray(['used' => 4, 'nearing' => true, 'reached' => false]);

    DatabaseInstance::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->team->id]);
    expect($guard->quota($this->team, 'databases'))->toMatchArray(['used' => 5, 'nearing' => false, 'reached' => true]);
});

it('never flags an unlimited quota', function () {
    onBusinessPlan($this->team);

    expect(app(PlanLimitGuard::class)->quota($this->team->fresh(), 'domains'))->toMatchArray(['limit' => null, 'nearing' => false, 'reached' => false]);
});
