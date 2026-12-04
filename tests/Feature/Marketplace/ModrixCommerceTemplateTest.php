<?php

declare(strict_types=1);

use App\Domains\Marketplace\Models\Template;
use App\Domains\Marketplace\Services\AdminLogin;
use App\Domains\Marketplace\Services\ComposeRenderer;
use App\Domains\Marketplace\Services\ComposeValidator;
use Database\Seeders\TemplateSeeder;
use Symfony\Component\Yaml\Yaml;

beforeEach(fn () => $this->seed(TemplateSeeder::class));

function modrix(): Template
{
    return Template::query()->where('slug', 'modrix-commerce')->sole();
}

it('lists Modrix Commerce under ecommerce and passes the safety checks', function () {
    $template = modrix();

    expect($template->category->value)->toBe('ecommerce')
        ->and($template->web_port)->toBe(8080)
        ->and($template->min_ram_mb)->toBe(1024)
        ->and((new ComposeValidator)->errors($template->docker_template, $template->environment_variables, $template->web_port))->toBe([]);
});

it('installs the store on first start from generated credentials, so there is no browser installer', function () {
    $compose = Yaml::parse(ComposeRenderer::placeholdersToVariables(modrix()->docker_template));
    $app = $compose['services']['app'];

    expect($app['image'])->toBe('ghcr.io/modrix-site/modrix-commerce:1.2.2')
        ->and($app['environment'])->toMatchArray([
            'APP_URL' => '${UPENTRA_URL}',
            'APP_KEY' => '${APP_KEY}',
            'DB_HOST' => 'db',
            'DB_PASSWORD' => '${DB_PASSWORD}',
            'ADMIN_EMAIL' => '${ADMIN_EMAIL}',
            'ADMIN_PASSWORD' => '${ADMIN_PASSWORD}',
        ])
        ->and($app['volumes'])->toBe(['storage:/var/www/html/storage'])
        ->and($compose['services']['db']['environment']['MYSQL_PASSWORD'])->toBe('${DB_PASSWORD}');
});

it('generates the admin password, app key and database password, and asks only for the email', function () {
    $variables = collect(modrix()->environment_variables)->keyBy('key');

    expect($variables['ADMIN_PASSWORD']['generate'])->toBe('password')
        ->and($variables['APP_KEY']['generate'])->toBe('secret')
        ->and($variables['DB_PASSWORD']['generate'])->toBe('password')
        ->and($variables['ADMIN_EMAIL']['generate'])->toBe('none');

    $values = app(ComposeRenderer::class)->values(modrix(), ['ADMIN_EMAIL' => 'owner@shop.test']);

    // Laravel needs a 32-character key for AES-256-CBC; the store needs a 12+ character password.
    expect(strlen($values['APP_KEY']))->toBe(32)
        ->and(strlen($values['ADMIN_PASSWORD']))->toBeGreaterThanOrEqual(12)
        ->and($values['STORE_NAME'])->toBe('My Store')
        ->and($values['STORE_CURRENCY'])->toBe('USD');
});

it('shows the admin email and generated password on the app page', function () {
    $login = app(AdminLogin::class)->render(modrix()->admin_login, [
        'ADMIN_EMAIL' => 'owner@shop.test',
        'ADMIN_PASSWORD' => 'Gen3ratedPassw0rdForTheStore123',
        'UPENTRA_URL' => 'https://shop.example.test',
    ]);

    expect($login)->toMatchArray([
        'setup' => 'credentials',
        'login_path' => '/login',
        'username' => 'owner@shop.test',
        'password' => 'Gen3ratedPassw0rdForTheStore123',
        'username_label' => 'Email',
    ]);
});
