<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Models\AuditLog;
use App\Domains\Deployments\Jobs\RunDeployment;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Domains\Drivers\FakeDns;
use App\Domains\Marketplace\Models\Template;
use App\Domains\Marketplace\Models\TemplateInstall;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerMetric;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    FakeDns::install();
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->server = Server::factory()->ready()->create(['team_id' => $this->owner->current_team_id, 'name' => 'web-1']);
    $this->template = Template::factory()->create([
        'name' => 'Directus', 'slug' => 'directus', 'version' => '11.3.5', 'min_ram_mb' => 1024, 'ready_path' => '/server/health',
        'environment_variables' => [
            ['key' => 'ADMIN_EMAIL', 'label' => 'Admin email', 'default' => null, 'required' => true, 'generate' => 'none'],
            ['key' => 'DB_PASSWORD', 'label' => 'Database password', 'default' => null, 'required' => true, 'generate' => 'password'],
        ],
        'docker_template' => "services:\n  web:\n    image: directus/directus:11.3.5\n    ports:\n      - \"127.0.0.1:{{UPENTRA_PORT}}:80\"\n    environment:\n      E: \"{{ADMIN_EMAIL}}\"\n      P: \"{{DB_PASSWORD}}\"\n",
    ]);
});

function installInput(Server $server, array $overrides = []): array
{
    return ['server' => $server->ulid, 'name' => 'cms', 'values' => ['ADMIN_EMAIL' => 'me@example.com'], ...$overrides];
}

it('installs a template as a docker app and starts its first deploy', function () {
    $this->actingAs($this->owner)->post('/marketplace/directus/install', installInput($this->server))
        ->assertRedirect();

    $app = Application::withoutTeamScope()->sole();
    $install = TemplateInstall::withoutTeamScope()->sole();
    $variables = $app->production()->variables()->pluck('value', 'key');
    expect($app->isTemplate())->toBeTrue()
        ->and($app->type)->toBe(AppType::Docker)
        ->and($app->repository_url)->toBeNull()
        ->and($app->health_check_path)->toBe('/server/health')
        ->and($app->port_blue)->not->toBeNull()
        ->and($app->domains()->where('kind', 'platform')->exists())->toBeTrue()
        ->and($install->template_id)->toBe($this->template->id)
        ->and($install->template_version)->toBe('11.3.5')
        ->and($install->compose)->toContain('${DB_PASSWORD}')
        ->and($variables['ADMIN_EMAIL'])->toBe('me@example.com')
        ->and($variables['DB_PASSWORD'])->toMatch('/^[A-Za-z0-9]{32}$/')
        ->and(Deployment::withoutTeamScope()->where('application_id', $app->id)->count())->toBe(1);
    Queue::assertPushed(RunDeployment::class);

    $audit = AuditLog::query()->where('action', 'template.installed')->sole();
    expect(json_encode($audit->changes))->toContain('directus')->toContain('DB_PASSWORD')->not->toContain($variables['DB_PASSWORD'])
        ->and(json_encode($audit->changes))->not->toContain('me@example.com');
});

it('refuses a server with too little memory', function () {
    ServerMetric::query()->forceCreate(['server_id' => $this->server->id, 'recorded_at' => now(), 'cpu_percent' => 1, 'load1' => 0,
        'memory_used_mb' => 100, 'memory_total_mb' => 512, 'disk_used_gb' => 1, 'disk_total_gb' => 20, 'net_rx_bytes' => 0, 'net_tx_bytes' => 0]);

    $this->actingAs($this->owner)->post('/marketplace/directus/install', installInput($this->server))
        ->assertSessionHasErrors(['server' => 'Directus needs at least 1 GB of memory; web-1 has 0.5 GB.']);
    expect(Application::withoutTeamScope()->exists())->toBeFalse();
});

it('installs when the server memory is unknown', function () {
    $this->actingAs($this->owner)->post('/marketplace/directus/install', installInput($this->server))->assertRedirect();

    expect(Application::withoutTeamScope()->exists())->toBeTrue();
});

it('rejects missing or unsafe input', function (array $values, string $message) {
    $this->actingAs($this->owner)->post('/marketplace/directus/install', installInput($this->server, ['values' => $values]))
        ->assertSessionHasErrors(['values.ADMIN_EMAIL' => $message]);
    expect(Application::withoutTeamScope()->exists())->toBeFalse();
})->with([
    'missing' => [[], 'Enter admin email.'],
    'quote' => [['ADMIN_EMAIL' => "o'neil@example.com"], "Admin email can't contain quotes or line breaks, or end with a backslash."],
]);

it('only installs active templates on the team ready servers for members who manage apps', function () {
    $stranger = User::factory()->withPersonalTeam()->create();
    $foreign = Server::factory()->ready()->create(['team_id' => $stranger->current_team_id]);
    $viewer = User::factory()->create();
    Team::query()->whereKey($this->owner->current_team_id)->sole()->members()->attach($viewer, ['role' => TeamRole::Viewer->value]);
    $viewer->forceFill(['current_team_id' => $this->owner->current_team_id])->save();

    $this->actingAs($this->owner)->post('/marketplace/directus/install', installInput($foreign))
        ->assertSessionHasErrors(['server' => 'Choose one of your ready servers.']);
    $this->actingAs($viewer)->post('/marketplace/directus/install', installInput($this->server))->assertForbidden();

    $this->template->forceFill(['is_active' => false])->save();
    $this->actingAs($this->owner)->post('/marketplace/directus/install', installInput($this->server))->assertNotFound();
    expect(Application::withoutTeamScope()->exists())->toBeFalse();
});
