<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Scripts\NginxSite;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Domains\Drivers\FakeDns;
use App\Domains\Marketplace\Models\Template;
use App\Domains\Marketplace\Models\TemplateInstall;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    FakeDns::install();
    FakeSshService::install();
    $this->owner = User::factory()->withPersonalTeam()->create();
    onBusinessPlan($this->owner->currentTeam);
    $server = Server::factory()->ready()->create(['team_id' => $this->owner->current_team_id]);
    $this->live = Application::factory()->create(['server_id' => $server->id, 'team_id' => $server->team_id,
        'repository_full_name' => null, 'auto_deploy' => true]);
    $this->actingAs($this->owner);
});

it('creates one isolated Git staging site and promotes only the reviewed revision', function () {
    $live = $this->live;
    $live->production()->variables()->create(['key' => 'DB_PASSWORD', 'value' => 'live-only']);
    $this->post(route('apps.staging.store', $live))->assertSessionHasNoErrors();
    $stage = Application::query()->where('staging_for_id', $live->id)->sole();
    $this->post(route('apps.staging.store', $live))->assertRedirect(route('apps.show', $stage));
    expect($stage->path())->not->toBe($live->path())
        ->and($stage->production()->variables()->count())->toBe(0)
        ->and($live->fresh()->auto_deploy)->toBeFalse()
        ->and($stage->domains()->where('kind', 'platform')->exists())->toBeTrue();
    $promote = route('apps.staging.promote', $live);
    $candidate = Deployment::factory()->create(['application_id' => $stage->id, 'team_id' => $stage->team_id,
        'commit_sha' => str_repeat('a', 40), 'status' => DeploymentStatus::Failed]);
    $this->post($promote, ['deployment' => $candidate->ulid])->assertSessionHasErrors('staging');
    $candidate->forceFill(['status' => DeploymentStatus::Completed])->save();
    $this->post($promote, ['deployment' => $candidate->ulid])->assertSessionHasNoErrors();
    expect($live->deployments()->sole()->commit_sha)->toBe($candidate->commit_sha);
    Deployment::factory()->create(['application_id' => $stage->id, 'team_id' => $stage->team_id]);
    $this->post($promote, ['deployment' => $candidate->ulid])->assertSessionHasErrors('staging');
});

it('uses a completed marketplace snapshot and preserves live credentials', function () {
    $live = $this->live;
    $template = Template::factory()->create(['slug' => 'ghost']);
    $live->forceFill(['source' => 'template'])->save();
    TemplateInstall::query()->forceCreate(['application_id' => $live->id, 'team_id' => $live->team_id,
        'template_id' => $template->id, 'compose' => 'original', 'template_version' => '1']);
    $live->production()->variables()->create(['key' => 'DB_PASSWORD', 'value' => 'live-only']);
    $this->post(route('apps.staging.store', $live))->assertSessionHasNoErrors();
    $stage = Application::query()->where('staging_for_id', $live->id)->sole();
    $snapshot = ['compose' => 'image: ghost:5', 'phpIni' => null];
    $release = Deployment::factory()->create(['application_id' => $stage->id, 'team_id' => $stage->team_id,
        'status' => DeploymentStatus::Completed]);
    $release->forceFill(['template_release' => $snapshot])->save();
    $this->post(route('apps.staging.promote', $live), ['deployment' => $release->ulid])->assertSessionHasNoErrors();
    expect($live->deployments()->sole()->template_release)->toBe($snapshot)
        ->and($live->production()->variables()->where('key', 'DB_PASSWORD')->first()->value)->toBe('live-only');
});

it('keeps staging sites out of search engines', function () {
    $site = ['slug' => 'shop', 'mode' => 'php', 'serverNames' => ['shop.example.com']];

    expect(NginxSite::render($site))->not->toContain('X-Robots-Tag')
        ->and(NginxSite::render([...$site, 'noIndex' => true]))->toContain('X-Robots-Tag "noindex, nofollow"');
});
