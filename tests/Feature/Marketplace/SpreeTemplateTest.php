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
function spreeCompose(): array
{
    return Yaml::parse(ComposeRenderer::placeholdersToVariables(
        Template::query()->where('slug', 'spree')->value('docker_template'),
    ));
}

it('lists Spree under ecommerce, publishing only the store port', function () {
    $template = Template::query()->where('slug', 'spree')->sole();
    $services = spreeCompose()['services'];
    $published = collect($services)->filter(fn (array $s) => isset($s['ports']));

    expect($template->is_active)->toBeTrue()
        ->and($template->category->value)->toBe('ecommerce')
        ->and($template->web_port)->toBe(3000)
        ->and($published->keys()->all())->toBe(['spree'])
        ->and($published->first()['image'])->toBe('ghcr.io/spree/spree:6.0.7')
        ->and($published->first()['ports'])->toBe(['127.0.0.1:${UPENTRA_PORT}:3000'])
        ->and($services['db']['image'])->toBe('postgres:18.1-alpine');
});

it('passes the compose and admin login checks', function () {
    $template = Template::query()->where('slug', 'spree')->sole();

    expect((new ComposeValidator)->errors($template->docker_template, $template->environment_variables, $template->web_port))->toBe([])
        ->and((new AdminLogin)->errors($template->admin_login, $template->environment_variables))->toBe([]);
});

it('generates every secret and only asks for the admin email', function () {
    $variables = collect(Template::query()->where('slug', 'spree')->sole()->environment_variables)->keyBy('key');

    expect($variables['ADMIN_EMAIL']['generate'])->toBe('none');

    foreach ($variables->except('ADMIN_EMAIL') as $key => $variable) {
        expect($variable['generate'])->not->toBe('none', "spree asks for {$key}");
    }
});

it('always sets the first admin, so the store cannot be claimed through a setup link', function () {
    $env = spreeCompose()['services']['spree']['environment'];

    expect($env['ADMIN_EMAIL'])->toBe('${ADMIN_EMAIL}')
        ->and($env['ADMIN_PASSWORD'])->toBe('${ADMIN_PASSWORD}')
        ->and($env['SECRET_KEY_BASE'])->toBe('${SECRET_KEY_BASE}${SECRET_KEY_BASE_2}')
        ->and($env['DATABASE_URL'])->toBe('postgres://spree:${DB_PASSWORD}@db:5432/spree_production')
        ->and($env['RAILS_ASSUME_SSL'])->toBe('true')
        ->and($env['RAILS_FORCE_SSL'])->toBe('false')
        ->and($env['SPREE_HOST'])->toBe('${UPENTRA_DOMAIN}');
});

it('shows the generated admin login once the store is installed', function () {
    Queue::fake();
    FakeDns::install();
    $owner = User::factory()->withPersonalTeam()->create();
    $server = Server::factory()->ready()->create(['team_id' => $owner->current_team_id, 'size' => null]);

    $this->actingAs($owner)->post('/marketplace/spree/install', [
        'server' => $server->ulid,
        'name' => 'shop',
        'values' => ['ADMIN_EMAIL' => 'owner@example.com'],
    ])->assertSessionHasNoErrors()->assertRedirect();

    $app = Application::withoutTeamScope()->latest('id')->firstOrFail();
    $app->domains()->update(['verified_at' => now(), 'certificate_status' => 'issued']);
    $host = $app->domains()->value('hostname');
    $password = $app->production()->variables()->where('key', 'ADMIN_PASSWORD')->value('value');

    $this->actingAs($owner)->get("/apps/{$app->ulid}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('app.adminLogin.url', "https://{$host}/dashboard/login")
        ->where('app.adminLogin.username', 'owner@example.com')
        ->where('app.adminLogin.password', $password));
});
