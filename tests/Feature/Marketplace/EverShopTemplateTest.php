<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Domains\Drivers\FakeDns;
use App\Domains\Marketplace\Models\Template;
use App\Domains\Marketplace\Services\AdminLogin;
use App\Domains\Marketplace\Services\ComposeRenderer;
use App\Domains\Marketplace\Services\ComposeValidator;
use App\Domains\Servers\Models\Server;
use App\Models\User;
use Database\Seeders\TemplateSeeder;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\Yaml\Yaml;

beforeEach(fn () => $this->seed(TemplateSeeder::class));

/** @return array<string, mixed> */
function everShopCompose(): array
{
    return Yaml::parse(ComposeRenderer::placeholdersToVariables(
        Template::query()->where('slug', 'evershop')->value('docker_template'),
    ));
}

it('lists EverShop under ecommerce, publishing only the store port', function () {
    $template = Template::query()->where('slug', 'evershop')->sole();
    $services = everShopCompose()['services'];
    $published = collect($services)->filter(fn (array $s) => isset($s['ports']));

    expect($template->is_active)->toBeTrue()
        ->and($template->category->value)->toBe('ecommerce')
        ->and($template->web_port)->toBe(3000)
        ->and($published->keys()->all())->toBe(['evershop'])
        ->and($published->first()['image'])->toBe('evershop/evershop:2.4.0')
        ->and($published->first()['ports'])->toBe(['127.0.0.1:${UPENTRA_PORT}:3000'])
        ->and($services['db']['image'])->toBe('postgres:16.6-alpine');
});

it('passes the compose and admin login checks', function () {
    $template = Template::query()->where('slug', 'evershop')->sole();

    expect((new ComposeValidator)->errors($template->docker_template, $template->environment_variables, $template->web_port))->toBe([])
        ->and((new AdminLogin)->errors($template->admin_login, $template->environment_variables))->toBe([]);
});

it('generates every secret and only asks for the admin email', function () {
    $variables = collect(Template::query()->where('slug', 'evershop')->sole()->environment_variables)->keyBy('key');

    expect($variables['ADMIN_EMAIL']['generate'])->toBe('none')
        ->and($variables['ADMIN_PASSWORD']['generate'])->toBe('password')
        ->and($variables['DB_PASSWORD']['generate'])->toBe('password');
});

it('creates the admin once and checks the row itself, keeping a password changed later', function () {
    $services = everShopCompose()['services'];
    $script = $services['setup']['command'][2];

    expect($services['setup']['image'])->toBe($services['evershop']['image'])
        ->and($services['setup']['restart'])->toBe('on-failure')
        ->and($services['setup']['environment']['DB_PASSWORD'])->toBe($services['evershop']['environment']['DB_PASSWORD'])
        ->and($script)->toStartWith('if [ -f /state/admin-created ]; then')
        ->and($script)->toContain('npm run user:create -- --name Admin --email "$$ADMIN_EMAIL" --password "$$ADMIN_PASSWORD"')
        ->and($script)->toContain('select 1 from admin_user where email = $$1')
        ->and($script)->toContain('touch /state/admin-created');
});

it('shows the generated admin login once the store is installed', function () {
    Queue::fake();
    FakeDns::install();
    $owner = User::factory()->withPersonalTeam()->create();
    $server = Server::factory()->ready()->create(['team_id' => $owner->current_team_id, 'size' => null]);

    $this->actingAs($owner)->post('/marketplace/evershop/install', [
        'server' => $server->ulid,
        'name' => 'shop',
        'values' => ['ADMIN_EMAIL' => 'owner@example.com'],
    ])->assertSessionHasNoErrors()->assertRedirect();

    $app = Application::withoutTeamScope()->latest('id')->firstOrFail();
    $app->domains()->update(['verified_at' => now(), 'certificate_status' => 'issued']);
    $host = $app->domains()->value('hostname');
    $password = $app->production()->variables()->where('key', 'ADMIN_PASSWORD')->value('value');

    $this->actingAs($owner)->get("/apps/{$app->ulid}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('app.adminLogin.url', "https://{$host}/admin/login")
        ->where('app.adminLogin.username', 'owner@example.com')
        ->where('app.adminLogin.password', $password));
});
