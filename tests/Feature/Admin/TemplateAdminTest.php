<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Models\AuditLog;
use App\Domains\Marketplace\Models\Template;
use App\Domains\Marketplace\Models\TemplateInstall;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

function templateForm(array $overrides = []): array
{
    return [
        'name' => 'Uptime Kuma',
        'slug' => 'uptime-kuma',
        'icon' => 'activity',
        'category' => 'dev_tools',
        'description' => 'Monitor your websites and get alerts.',
        'version' => '1.23.16',
        'web_port' => 3001,
        'min_ram_mb' => 256,
        'ready_path' => '/',
        'ready_timeout' => 180,
        'is_active' => true,
        'environment_variables' => [],
        'docker_template' => "services:\n  kuma:\n    image: louislam/uptime-kuma:1.23.16\n    ports:\n      - \"127.0.0.1:{{UPENTRA_PORT}}:3001\"\n    volumes:\n      - data:/app/data\nvolumes:\n  data:\n",
        ...$overrides,
    ];
}

beforeEach(fn () => $this->admin = User::factory()->withPersonalTeam()->superAdmin()->create());

it('keeps template admin to super admins', function () {
    $user = User::factory()->withPersonalTeam()->create();

    $this->actingAs($user)->get('/admin/templates')->assertForbidden();
    $this->actingAs($user)->post('/admin/templates', templateForm())->assertForbidden();
});

it('lists templates with how often each is installed', function () {
    $template = Template::factory()->create(['name' => 'Ghost']);
    $app = Application::factory()->create();
    TemplateInstall::query()->forceCreate(['team_id' => $app->team_id, 'application_id' => $app->id, 'template_id' => $template->id, 'template_version' => '5', 'compose' => 'x']);

    $this->actingAs($this->admin)->get('/admin/templates')->assertInertia(fn (AssertableInertia $page) => $page
        ->component('admin/templates/index')
        ->where('templates.0.name', 'Ghost')
        ->where('templates.0.installs', 1));
});

it('adds a template that passes the safety checks', function () {
    $this->actingAs($this->admin)->post('/admin/templates', templateForm())->assertRedirect('/admin/templates');

    $template = Template::query()->where('slug', 'uptime-kuma')->sole();
    expect($template->web_port)->toBe(3001)
        ->and(AuditLog::query()->where('action', 'template.created')->exists())->toBeTrue();
});

it('shows each safety problem under the compose field', function () {
    $compose = "services:\n  kuma:\n    image: louislam/uptime-kuma:latest\n    privileged: true\n    ports:\n      - \"3001:3001\"\n";

    $this->actingAs($this->admin)->post('/admin/templates', templateForm(['docker_template' => $compose]))
        ->assertSessionHasErrors('docker_template');

    $errors = session('errors')->get('docker_template');
    expect($errors)->toContain('Service kuma uses privileged, which is not allowed.')
        ->toContain('Service kuma must use an image with a version tag, not "louislam/uptime-kuma:latest".')
        ->and(Template::query()->exists())->toBeFalse();
});

it('validates the form fields', function (array $overrides, string $field) {
    $this->actingAs($this->admin)->post('/admin/templates', templateForm($overrides))->assertSessionHasErrors($field);
})->with([
    'bad slug' => [['slug' => 'Uptime Kuma'], 'slug'],
    'unknown category' => [['category' => 'games'], 'category'],
    'port out of range' => [['web_port' => 70000], 'web_port'],
    'relative ready path' => [['ready_path' => 'health'], 'ready_path'],
    'variable without label' => [['environment_variables' => [['key' => 'A_KEY', 'label' => '', 'default' => null, 'required' => false, 'generate' => 'none']]], 'environment_variables.0.label'],
]);

it('updates a template but locks the slug once it has been installed', function () {
    $template = Template::factory()->create(['slug' => 'kuma', 'name' => 'Kuma']);
    $form = templateForm(['slug' => 'kuma']);

    $this->actingAs($this->admin)->put("/admin/templates/{$template->id}", [...$form, 'name' => 'Uptime Kuma'])->assertRedirect();
    expect($template->fresh()->name)->toBe('Uptime Kuma')
        ->and(AuditLog::query()->where('action', 'template.updated')->exists())->toBeTrue();

    $app = Application::factory()->create();
    TemplateInstall::query()->forceCreate(['team_id' => $app->team_id, 'application_id' => $app->id, 'template_id' => $template->id, 'template_version' => '1', 'compose' => 'x']);

    $this->actingAs($this->admin)->put("/admin/templates/{$template->id}", [...$form, 'slug' => 'kuma-2'])
        ->assertSessionHasErrors(['slug' => "The slug can't change once the app has been installed."]);
});

it('retires a template from the marketplace and brings it back', function () {
    $template = Template::factory()->create(['slug' => 'kuma']);
    $user = User::factory()->withPersonalTeam()->create();

    $this->actingAs($this->admin)->post("/admin/templates/{$template->id}/toggle")->assertRedirect();
    expect($template->fresh()->is_active)->toBeFalse()
        ->and(AuditLog::query()->where('action', 'template.retired')->exists())->toBeTrue();
    $this->actingAs($user)->get('/marketplace/kuma')->assertNotFound();

    $this->actingAs($this->admin)->post("/admin/templates/{$template->id}/toggle");
    expect($template->fresh()->is_active)->toBeTrue();
});
