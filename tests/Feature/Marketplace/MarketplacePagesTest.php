<?php

declare(strict_types=1);

use App\Domains\Domains\Drivers\FakeDns;
use App\Domains\Marketplace\Actions\InstallTemplate;
use App\Domains\Marketplace\Models\Template;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerMetric;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->template = Template::factory()->create([
        'name' => 'Directus', 'slug' => 'directus', 'min_ram_mb' => 2048,
        'environment_variables' => [
            ['key' => 'ADMIN_EMAIL', 'label' => 'Admin email', 'default' => null, 'required' => true, 'generate' => 'none'],
            ['key' => 'APP_SECRET', 'label' => 'Token secret', 'default' => null, 'required' => true, 'generate' => 'secret'],
        ],
    ]);
});

it('lists active templates without their compose files', function () {
    Template::factory()->create(['name' => 'Retired', 'is_active' => false]);

    $this->actingAs($this->owner)->get('/marketplace')
        ->assertInertia(fn (AssertableInertia $page) => $page->component('marketplace/index')
            ->has('templates', 1)
            ->where('templates.0.slug', 'directus')
            ->where('templates.0.categoryLabel', 'Dev tools')
            ->where('templates.0.minRamMb', 2048)
            ->missing('templates.0.docker_template')
            ->where('can.install', true))
        ->assertDontSee('nginx:1.27-alpine');
});

it('shows what the customer enters, what is generated and which servers fit', function () {
    $big = Server::factory()->ready()->create(['team_id' => $this->owner->current_team_id, 'name' => 'big']);
    $small = Server::factory()->ready()->create(['team_id' => $this->owner->current_team_id, 'name' => 'small']);
    ServerMetric::query()->forceCreate(['server_id' => $small->id, 'recorded_at' => now(), 'cpu_percent' => 1, 'load1' => 0,
        'memory_used_mb' => 100, 'memory_total_mb' => 1024, 'disk_used_gb' => 1, 'disk_total_gb' => 20, 'net_rx_bytes' => 0, 'net_tx_bytes' => 0]);

    $this->actingAs($this->owner)->get('/marketplace/directus')
        ->assertInertia(fn (AssertableInertia $page) => $page->component('marketplace/show')
            ->has('template.inputs', 1)
            ->where('template.inputs.0.key', 'ADMIN_EMAIL')
            ->where('template.generated', ['Token secret'])
            ->where('servers.0.name', 'big')->where('servers.0.enoughMemory', true)
            ->where('servers.1.name', 'small')->where('servers.1.enoughMemory', false)->where('servers.1.memoryMb', 1024));
});

it('returns 404 for retired templates', function () {
    $this->template->forceFill(['is_active' => false])->save();

    $this->actingAs($this->owner)->get('/marketplace/directus')->assertNotFound();
});

it('shows where a marketplace app came from and hides git settings', function () {
    Queue::fake();
    FakeDns::install();
    $server = Server::factory()->ready()->create(['team_id' => $this->owner->current_team_id]);
    $app = app(InstallTemplate::class)->handle(Team::query()->whereKey($this->owner->current_team_id)->sole(), $this->owner, $this->template,
        ['server' => $server->ulid, 'name' => 'cms', 'values' => ['ADMIN_EMAIL' => 'me@example.com']]);
    $secret = $app->production()->variables()->where('key', 'APP_SECRET')->value('value');

    $this->actingAs($this->owner)->get("/apps/{$app->ulid}")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('app.template.name', 'Directus')
            ->where('app.template.slug', 'directus')
            ->where('app.repositoryProvider', 'template'));

    $viewer = User::factory()->create();
    Team::query()->whereKey($this->owner->current_team_id)->sole()->members()->attach($viewer, ['role' => 'viewer']);
    $viewer->forceFill(['current_team_id' => $this->owner->current_team_id])->save();
    $this->actingAs($viewer)->get("/apps/{$app->ulid}")->assertDontSee($secret);
});
