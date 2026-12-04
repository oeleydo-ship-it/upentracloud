<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Models\AuditLog;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Domains\Drivers\FakeDns;
use App\Domains\Marketplace\Models\Template;
use App\Domains\Marketplace\Models\TemplateInstall;
use App\Domains\Marketplace\Services\ComposeRenderer;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    FakeDns::install();
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->server = Server::factory()->ready()->create(['team_id' => $this->owner->current_team_id]);
    $this->template = Template::factory()->create([
        'name' => 'Directus', 'slug' => 'directus', 'version' => '11.3.5',
        'environment_variables' => [
            ['key' => 'ADMIN_EMAIL', 'label' => 'Admin email', 'default' => null, 'required' => true, 'generate' => 'none'],
            ['key' => 'DB_PASSWORD', 'label' => 'Database password', 'default' => null, 'required' => true, 'generate' => 'password'],
        ],
        'docker_template' => "services:\n  web:\n    image: directus/directus:11.3.5\n    ports:\n      - \"127.0.0.1:{{UPENTRA_PORT}}:80\"\n    environment:\n      E: \"{{ADMIN_EMAIL}}\"\n      P: \"{{DB_PASSWORD}}\"\n",
    ]);

    $this->actingAs($this->owner)->post('/marketplace/directus/install', [
        'server' => $this->server->ulid, 'name' => 'cms', 'values' => ['ADMIN_EMAIL' => 'me@example.com'],
    ])->assertRedirect();

    $this->app_ = Application::withoutTeamScope()->sole();
    $this->before = $this->app_->production()->variables()->pluck('value', 'key')->all();
    Deployment::withoutTeamScope()->delete();
});

/** The template moves to 11.4.0 with a changed compose; $variables replaces its variable list. */
function bumpDirectus(Template $template, ?array $variables = null): void
{
    $template->forceFill([
        'version' => '11.4.0',
        'docker_template' => str_replace('11.3.5', '11.4.0', $template->docker_template),
        ...($variables === null ? [] : ['environment_variables' => $variables]),
    ])->save();
}

it('re-renders the compose and redeploys with the same values', function () {
    bumpDirectus($this->template);

    $this->post(route('apps.template.reapply', $this->app_))->assertRedirect()->assertSessionHasNoErrors();

    $install = TemplateInstall::withoutTeamScope()->sole();
    $deployment = Deployment::withoutTeamScope()->sole();
    $audit = AuditLog::query()->where('action', 'app.template_reapplied')->sole();
    expect($install->compose)->toBe(app(ComposeRenderer::class)->compose($this->template->fresh()))
        ->and($install->compose)->toContain('directus/directus:11.4.0')
        ->and($install->template_version)->toBe('11.4.0')
        ->and($this->app_->production()->variables()->pluck('value', 'key')->all())->toBe($this->before)
        ->and($deployment->commit_message)->toBe('Re-applied Directus 11.4.0')
        ->and(json_encode($audit->changes))->not->toContain($this->before['DB_PASSWORD'])->not->toContain('me@example.com');
});

it('fills new variables from generate and defaults', function () {
    bumpDirectus($this->template, [
        ...$this->template->environment_variables,
        ['key' => 'NEW_SECRET', 'label' => 'New secret', 'default' => null, 'required' => true, 'generate' => 'password'],
        ['key' => 'NEW_MODE', 'label' => 'Mode', 'default' => 'fast', 'required' => false, 'generate' => 'none'],
    ]);

    $this->post(route('apps.template.reapply', $this->app_))->assertSessionHasNoErrors();

    $values = $this->app_->production()->variables()->pluck('value', 'key');
    expect($values['NEW_SECRET'])->toMatch('/^[A-Za-z0-9]{32}$/')
        ->and($values['NEW_MODE'])->toBe('fast')
        ->and($values['DB_PASSWORD'])->toBe($this->before['DB_PASSWORD']);
});

it('keeps variables the template no longer declares', function () {
    bumpDirectus($this->template, [$this->template->environment_variables[1]]);

    $this->post(route('apps.template.reapply', $this->app_))->assertSessionHasNoErrors();

    expect($this->app_->production()->variables()->where('key', 'ADMIN_EMAIL')->value('value'))->toBe('me@example.com');
});

it('refuses when a new required value is missing', function () {
    bumpDirectus($this->template, [
        ...$this->template->environment_variables,
        ['key' => 'SMTP_HOST', 'label' => 'SMTP host', 'default' => null, 'required' => true, 'generate' => 'none'],
    ]);
    $compose = TemplateInstall::withoutTeamScope()->sole()->compose;

    $this->post(route('apps.template.reapply', $this->app_))
        ->assertSessionHasErrors(['runtime' => "Set SMTP_HOST in the app's environment first, then re-apply."]);

    expect(Deployment::withoutTeamScope()->exists())->toBeFalse()
        ->and(TemplateInstall::withoutTeamScope()->sole()->compose)->toBe($compose);
});

it('apply updates uses the re-rendered compose', function () {
    bumpDirectus($this->template);

    $this->post(route('apps.updates.apply', $this->app_))->assertRedirect()->assertSessionHasNoErrors();

    expect(TemplateInstall::withoutTeamScope()->sole()->compose)->toContain('directus/directus:11.4.0');
});

it('reports an update when only the compose changed', function () {
    FakeSshService::install();
    $this->template->forceFill(['docker_template' => $this->template->docker_template."volumes:\n  data: {}\n"])->save();

    $this->getJson(route('apps.updates.check', $this->app_))
        ->assertOk()
        ->assertJsonPath('templateUpdate.hasUpdate', true)
        ->assertJsonPath('templateUpdate.latestVersion', '11.3.5');
});

it('is only for marketplace apps', function () {
    $plain = Application::factory()->create(['team_id' => $this->owner->current_team_id, 'server_id' => $this->server->id]);

    $this->post(route('apps.template.reapply', $plain))
        ->assertSessionHasErrors(['runtime' => "{$plain->name} wasn't installed from the marketplace."]);
});

it('moves the health check to the template\'s new ready path', function () {
    bumpDirectus($this->template);
    $this->template->forceFill(['ready_path' => '/server/ping'])->save();

    $this->post(route('apps.template.reapply', $this->app_))->assertSessionHasNoErrors();

    expect($this->app_->fresh()->health_check_path)->toBe('/server/ping');
});

it('changes nothing when the plan has no deploys left', function () {
    bumpDirectus($this->template);
    Deployment::factory()->count(50)->create(['application_id' => $this->app_->id, 'team_id' => $this->app_->team_id]);
    $compose = TemplateInstall::withoutTeamScope()->sole()->compose;

    $this->post(route('apps.template.reapply', $this->app_))->assertSessionHasErrors('runtime');

    expect(TemplateInstall::withoutTeamScope()->sole()->compose)->toBe($compose)
        ->and(TemplateInstall::withoutTeamScope()->sole()->template_version)->toBe('11.3.5');
});
