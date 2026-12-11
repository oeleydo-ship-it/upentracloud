<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Jobs\CloneApplicationJob;
use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Models\EnvironmentVariable;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Domains\Models\Domain;
use App\Domains\Notifications\Models\InboxNotice;
use App\Domains\Notifications\Notifications\SiteCloneFinished;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

function makeCloneOwner(): array
{
    $user = User::factory()->create();
    $team = Team::factory()->create(['owner_id' => $user->id]);
    $user->forceFill(['current_team_id' => $team->id])->save();

    return ['user' => $user, 'team' => $team];
}

it('clones a site to the same server with another domain, copies env, and sends completion notification', function (): void {
    Queue::fake();
    Notification::fake();
    $ssh = FakeSshService::install();

    ['user' => $user, 'team' => $team] = makeCloneOwner();
    $server = Server::factory()->for($team)->create(['status' => ServerStatus::Ready]);
    $source = Application::factory()->for($team)->for($server)->create([
        'name' => 'shop',
        'slug' => 'shop',
        'type' => AppType::Laravel,
        'php_version' => '8.3',
    ]);

    EnvironmentVariable::query()->create([
        'environment_id' => $source->production()->id,
        'key' => 'APP_URL',
        'value' => 'https://shop.example.com',
    ]);
    EnvironmentVariable::query()->create([
        'environment_id' => $source->production()->id,
        'key' => 'STRIPE_SECRET',
        'value' => 'sk_live_copied_secret_12345',
    ]);

    $response = $this->actingAs($user)
        ->post("/apps/{$source->ulid}/clone", [
            'name' => 'shop-staging',
            'server' => $server->ulid,
            'domain' => 'staging.example.com',
        ])
        ->assertRedirect();

    $cloned = Application::withoutTeamScope()->where('name', 'shop-staging')->sole();
    expect($cloned->server_id)->toBe($server->id)
        ->and($cloned->php_version)->toBe('8.3')
        ->and(Domain::withoutTeamScope()->where('application_id', $cloned->id)->where('hostname', 'staging.example.com')->exists())->toBeTrue();

    $clonedEnv = $cloned->production()->variables()->pluck('value', 'key');
    expect($clonedEnv->get('APP_URL'))->toBe('https://staging.example.com')
        ->and($clonedEnv->get('STRIPE_SECRET'))->toBe('sk_live_copied_secret_12345');

    Queue::assertPushed(CloneApplicationJob::class, fn (CloneApplicationJob $job) => $job->sourceAppId === $source->id && $job->targetAppId === $cloned->id);

    $deployment = Deployment::withoutTeamScope()->where('application_id', $cloned->id)->sole();
    $job = new CloneApplicationJob($source->id, $cloned->id, $deployment->id, $user->id);
    app()->call([$job, 'handle']);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Completed)
        ->and(collect($ssh->scripts)->contains(fn ($s) => str_contains($s['script'], 'cp -a "$src_current/." "$release/"')))->toBeTrue()
        ->and(InboxNotice::withoutTeamScope()->where('user_id', $user->id)->exists())->toBeTrue();

    Notification::assertSentTo($user, SiteCloneFinished::class, fn (SiteCloneFinished $n) => $n->succeeded && $n->target->is($cloned));
});

it('transfers a cloned site to another server with zero downtime and notifies on completion', function (): void {
    Queue::fake();
    Notification::fake();
    $ssh = FakeSshService::install();

    ['user' => $user, 'team' => $team] = makeCloneOwner();
    $sourceServer = Server::factory()->for($team)->create(['name' => 'srv-a', 'status' => ServerStatus::Ready]);
    $targetServer = Server::factory()->for($team)->create(['name' => 'srv-b', 'status' => ServerStatus::Ready]);

    $source = Application::factory()->for($team)->for($sourceServer)->create([
        'name' => 'portal',
        'slug' => 'portal',
        'type' => AppType::Laravel,
    ]);
    EnvironmentVariable::query()->create([
        'environment_id' => $source->production()->id,
        'key' => 'API_KEY',
        'value' => 'cross_server_secret_key_99',
    ]);

    $this->actingAs($user)
        ->post("/apps/{$source->ulid}/clone", [
            'name' => 'portal-eu',
            'server' => $targetServer->ulid,
        ])
        ->assertRedirect();

    $cloned = Application::withoutTeamScope()->where('name', 'portal-eu')->sole();
    $deployment = Deployment::withoutTeamScope()->where('application_id', $cloned->id)->sole();
    $ssh->files["/root/.upentra/uploads/clone-{$deployment->ulid}.tar.gz"] = 'fake-tar-gz-bytes';

    $job = new CloneApplicationJob($source->id, $cloned->id, $deployment->id, $user->id);
    app()->call([$job, 'handle']);

    expect($cloned->server_id)->toBe($targetServer->id)
        ->and($deployment->fresh()->status)->toBe(DeploymentStatus::Completed)
        ->and(collect($ssh->scripts)->contains(fn ($s) => $s['server'] === $sourceServer->id && str_contains($s['script'], 'tar -czf')))->toBeTrue()
        ->and(collect($ssh->scripts)->contains(fn ($s) => $s['server'] === $targetServer->id && str_contains($s['script'], 'tar -xzf')))->toBeTrue();

    Notification::assertSentTo($user, SiteCloneFinished::class, fn (SiteCloneFinished $n) => $n->succeeded && $n->target->is($cloned));
});

it('forbids cloning a site onto another team server', function (): void {
    ['user' => $user, 'team' => $team] = makeCloneOwner();
    $server = Server::factory()->for($team)->create(['status' => ServerStatus::Ready]);
    $source = Application::factory()->for($team)->for($server)->create(['type' => AppType::Laravel]);

    $otherOwner = User::factory()->create();
    $otherTeam = Team::factory()->create(['owner_id' => $otherOwner->id]);
    $otherServer = Server::factory()->for($otherTeam)->create(['status' => ServerStatus::Ready]);

    $this->actingAs($user)
        ->post("/apps/{$source->ulid}/clone", [
            'name' => 'hijack-clone',
            'server' => $otherServer->ulid,
        ])
        ->assertSessionHasErrors('server');
});
