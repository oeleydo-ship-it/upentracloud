<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Services\PhpRuntimeService;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Deployments\Scripts\NginxSite;
use App\Domains\Marketplace\Models\Template;
use App\Domains\Marketplace\Models\TemplateInstall;
use App\Domains\Marketplace\Services\ComposeRenderer;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Models\User;
use Symfony\Component\Yaml\Yaml;

it('allows configuring PHP version and memory limit on Git-deployed apps and reloads Nginx live', function () {
    $ssh = FakeSshService::install();

    $owner = User::factory()->withPersonalTeam()->create();
    $server = Server::factory()->ready()->create([
        'team_id' => $owner->current_team_id,
        'php_inventory' => [
            ['version' => '8.2', 'fpmInstalled' => true, 'fpmStatus' => 'active'],
            ['version' => '8.4', 'fpmInstalled' => true, 'fpmStatus' => 'active'],
        ],
    ]);

    $app = Application::factory()->create([
        'team_id' => $server->team_id,
        'server_id' => $server->id,
        'source' => 'git',
        'type' => AppType::Laravel,
        'detected_type' => AppType::Laravel,
        'branch' => 'main',
    ]);

    Deployment::factory()->create([
        'team_id' => $server->team_id,
        'application_id' => $app->id,
        'status' => DeploymentStatus::Completed,
    ]);

    $this->actingAs($owner)
        ->patch(route('apps.update', $app), [
            'name' => $app->name,
            'branch' => 'main',
            'auto_deploy' => false,
            'type' => AppType::Laravel->value,
            'php_version' => '8.2',
            'php_memory_limit' => '512M',
            'client_max_body_size' => '128m',
            'proxy_read_timeout' => 300,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $app->refresh();
    expect($app->php_version)->toBe('8.2')
        ->and($app->php_memory_limit)->toBe('512M');

    $nginxConfig = NginxSite::render([
        'slug' => $app->slug,
        'mode' => 'php',
        'serverNames' => ['demo.test'],
        'phpVersion' => '8.2',
        'phpMemoryLimit' => '512M',
        'clientMaxBodySize' => '128m',
        'proxyReadTimeout' => 300,
    ]);

    expect($nginxConfig)
        ->toContain('fastcgi_pass unix:/run/php/php8.2-fpm.sock;')
        ->toContain('fastcgi_param PHP_VALUE "memory_limit=512M\nupload_max_filesize=128M\npost_max_size=128M\nmax_execution_time=300";');

    // Live Nginx install script was dispatched on save.
    expect($ssh->scripts)->not->toBeEmpty();
});

it('supports PHP version switching and upentra.ini for WooCommerce and Joomla marketplace templates', function (string $templateFile, string $slug, string $serviceName, string $expectedPrefix) {
    $source = Yaml::parseFile(database_path("templates/{$templateFile}"));
    $snapshot = ComposeRenderer::placeholdersToVariables($source['compose']);

    $install = new TemplateInstall;
    $install->forceFill(['compose' => $snapshot])
        ->setRelation('template', (new Template)->forceFill(['slug' => $slug]));

    expect(PhpRuntimeService::supportsTemplate($install))->toBeTrue()
        ->and(PhpRuntimeService::templateVersions($install))->toContain('8.2', '8.3', '8.4');

    $site = new Application;
    $site->forceFill([
        'php_version' => '8.4',
        'php_memory_limit' => '512M',
        'client_max_body_size' => '256m',
        'proxy_read_timeout' => 600,
    ]);

    $release = PhpRuntimeService::releaseForTemplate($site, $install);
    $parsed = Yaml::parse($release['compose']);

    expect($parsed['services'][$serviceName]['image'])->toStartWith($expectedPrefix)->toContain('-php8.4-apache')
        ->and($parsed['services'][$serviceName]['volumes'])->toContain('./upentra.ini:/usr/local/etc/php/conf.d/zz-upentra.ini:ro')
        ->and($release['phpIni'])->toContain(
            'expose_php = Off',
            'memory_limit = 512M',
            'upload_max_filesize = 256M',
            'post_max_size = 256M',
            'max_execution_time = 600',
        );
})->with([
    ['woocommerce.yaml', 'woocommerce', 'wordpress', 'wordpress:'],
    ['joomla.yaml', 'joomla', 'joomla', 'joomla:'],
]);

it('supports PHP memory and upload overrides for other PHP marketplace templates like Drupal and Mautic', function (string $templateFile, string $slug) {
    $source = Yaml::parseFile(database_path("templates/{$templateFile}"));
    $snapshot = ComposeRenderer::placeholdersToVariables($source['compose']);

    $owner = User::factory()->withPersonalTeam()->create();
    $server = Server::factory()->ready()->create(['team_id' => $owner->current_team_id]);
    $site = Application::factory()->create([
        'team_id' => $server->team_id,
        'server_id' => $server->id,
        'source' => 'template',
    ]);
    $template = Template::factory()->create(['slug' => $slug]);
    $install = new TemplateInstall;
    $install->forceFill([
        'application_id' => $site->id,
        'team_id' => $server->team_id,
        'template_id' => $template->id,
        'template_version' => $source['version'],
        'compose' => $snapshot,
    ])->save();

    $this->actingAs($owner)
        ->patch(route('apps.update', $site), [
            'php_memory_limit' => '1024M',
            'client_max_body_size' => '128m',
        ])
        ->assertSessionHasNoErrors();

    $site->refresh();
    expect($site->php_memory_limit)->toBe('1024M');

    $release = PhpRuntimeService::releaseForTemplate($site, $install->load('template'));
    expect($release['phpIni'])->toContain('memory_limit = 1024M', 'upload_max_filesize = 128M');
})->with([
    ['drupal.yaml', 'drupal'],
    ['mautic.yaml', 'mautic'],
]);
