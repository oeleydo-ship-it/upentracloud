<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Models\AuditLog;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

function rollbackServer(): FakeSshService
{
    return FakeSshService::install()
        ->respondTo('/git clone/', new CommandResult(0, "::sha:: 9999999\n::message:: Again\n", false))
        ->respondTo('/echo "::files::/', new CommandResult(0, '::files:: '.base64_encode("artisan\ncomposer.json\n")."\n", false))
        ->respondTo('/http_code/', new CommandResult(0, "::http:: 200\n", false));
}

function completedDeploy(Application $app, string $sha): Deployment
{
    $deployment = Deployment::factory()->create(['application_id' => $app->id, 'commit_sha' => $sha, 'commit_message' => "Commit {$sha}"]);
    $deployment->forceFill([
        'status' => DeploymentStatus::Completed,
        'release_path' => $app->path().'/releases/'.$deployment->ulid,
        'finished_at' => now(),
    ])->save();

    return $deployment;
}

function rollbackOwner(Application $app): User
{
    $owner = User::query()->whereKey(Team::query()->whereKey($app->team_id)->value('owner_id'))->sole();
    $owner->forceFill(['current_team_id' => $app->team_id])->save();

    return $owner;
}

it('rolls back to an earlier release without cloning, installing or building', function () {
    $ssh = rollbackServer();
    $app = Application::factory()->type(AppType::Laravel)->create();
    $old = completedDeploy($app, 'aaaaaaa');
    completedDeploy($app, 'bbbbbbb');

    $this->actingAs(rollbackOwner($app))->post("/apps/{$app->ulid}/deployments/{$old->ulid}/rollback")->assertRedirect("/apps/{$app->ulid}");

    $rollback = Deployment::withoutTeamScope()->where('trigger', 'rollback')->sole();
    expect($rollback->status)->toBe(DeploymentStatus::Completed)
        ->and($rollback->rollback_of)->toBe($old->id)
        ->and($rollback->commit_sha)->toBe('aaaaaaa')
        ->and($rollback->release_path)->toBe($old->release_path)
        ->and($rollback->stages()->pluck('status', 'stage')->map->value->all())
        ->toBe(['cloning' => 'done', 'installing' => 'skipped', 'building' => 'skipped', 'deploying' => 'done', 'testing' => 'done']);
    $scripts = collect($ssh->scripts)->pluck('script')->implode("\n");
    expect($scripts)->not->toContain('git clone')->not->toContain('composer install')
        ->toContain("release='{$old->release_path}'");
    expect(AuditLog::query()->where('action', 'app.rolled_back')->exists())->toBeTrue();
});

it('refuses to roll back to a release that was cleaned up', function () {
    Queue::fake();
    $app = Application::factory()->create();
    $pruned = completedDeploy($app, 'aaaaaaa');
    foreach (range(1, 5) as $i) {
        completedDeploy($app, "bbbbbb{$i}");
    }

    $this->actingAs(rollbackOwner($app))->post("/apps/{$app->ulid}/deployments/{$pruned->ulid}/rollback")
        ->assertSessionHasErrors(['deployment' => 'That release is no longer on the server. Redeploy that commit instead.']);
    expect(Deployment::withoutTeamScope()->where('trigger', 'rollback')->exists())->toBeFalse();
});

it('refuses to roll back to a failed or already live deploy', function () {
    Queue::fake();
    $app = Application::factory()->create();
    $failed = Deployment::factory()->create(['application_id' => $app->id, 'status' => DeploymentStatus::Failed]);
    $live = completedDeploy($app, 'ccccccc');

    $this->actingAs(rollbackOwner($app))->post("/apps/{$app->ulid}/deployments/{$failed->ulid}/rollback")
        ->assertSessionHasErrors(['deployment' => 'Only a successful deploy can be rolled back to.']);
    $this->actingAs(rollbackOwner($app))->post("/apps/{$app->ulid}/deployments/{$live->ulid}/rollback")
        ->assertSessionHasErrors(['deployment' => 'That release is already live.']);
});

it('redeploys the same commit through the whole pipeline', function () {
    $ssh = rollbackServer();
    $app = Application::factory()->type(AppType::Laravel)->create();
    $old = completedDeploy($app, 'abc1234def');

    $this->actingAs(rollbackOwner($app))->post("/apps/{$app->ulid}/deployments/{$old->ulid}/redeploy")->assertRedirect();

    $redeploy = Deployment::withoutTeamScope()->where('trigger', 'redeploy')->sole();
    expect($redeploy->status)->toBe(DeploymentStatus::Completed)->and($redeploy->rollback_of)->toBeNull();
    $ssh->assertRanScriptContaining("checkout --quiet 'abc1234def'");
    $ssh->assertRanScriptContaining('composer install');
});

it('keeps viewers and other teams from rolling back', function () {
    Queue::fake();
    $app = Application::factory()->create();
    $old = completedDeploy($app, 'aaaaaaa');
    completedDeploy($app, 'bbbbbbb');
    $viewer = User::factory()->create();
    Team::query()->whereKey($app->team_id)->sole()->members()->attach($viewer, ['role' => TeamRole::Viewer->value]);
    $viewer->forceFill(['current_team_id' => $app->team_id])->save();
    $stranger = User::factory()->withPersonalTeam()->create();

    $this->actingAs($viewer)->post("/apps/{$app->ulid}/deployments/{$old->ulid}/rollback")->assertForbidden();
    $this->actingAs($stranger)->post("/apps/{$app->ulid}/deployments/{$old->ulid}/rollback")->assertNotFound();
    $this->actingAs($viewer)->post("/apps/{$app->ulid}/deployments/{$old->ulid}/redeploy")->assertForbidden();
});
