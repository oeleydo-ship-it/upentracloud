<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Scripts\NginxSite;
use App\Domains\Marketplace\Models\Template;
use App\Domains\Marketplace\Models\TemplateInstall;
use App\Domains\Marketplace\Services\ComposeRenderer;
use App\Domains\Marketplace\Services\WordPressRuntime;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;
use Symfony\Component\Yaml\Yaml;

it('renders site-specific PHP settings from the installed WordPress snapshot', function (string $version) {
    $source = Yaml::parseFile(database_path('templates/wordpress.yaml'));
    $snapshot = ComposeRenderer::placeholdersToVariables($source['compose']);
    $install = new TemplateInstall;
    $install->forceFill(['compose' => $snapshot])->setRelation('template', (new Template)->forceFill(['slug' => 'wordpress']));
    $site = new Application;
    expect(WordPressRuntime::release($site, $install))->toBe(['compose' => $snapshot, 'phpIni' => null]);

    $site->forceFill(['php_version' => $version, 'php_memory_limit' => '256M', 'client_max_body_size' => '128m']);
    $release = WordPressRuntime::release($site, $install);
    $expected = Yaml::parse($snapshot);
    $expected['services']['wordpress']['image'] = "wordpress:6.7.1-php{$version}-apache";
    $expected['services']['wordpress']['volumes'][] = './upentra.ini:/usr/local/etc/php/conf.d/zz-upentra.ini:ro';
    expect(Yaml::parse($release['compose']))->toBe($expected)
        ->and($release['phpIni'])->toContain('memory_limit = 256M', 'post_max_size = 128M', 'upload_max_filesize = 128M', 'expose_php = Off');
})->with(['8.2', '8.3']);

it('places site authentication inside the PHP handler', function () {
    $config = NginxSite::render(['slug' => 'demo', 'mode' => 'php', 'serverNames' => ['demo.test'], 'basicAuth' => true]);
    expect($config)->toMatch('/location ~ [^{]+php\$ \{\s+auth_basic "Restricted";/');
});

it('validates PHP settings and persists them only for an authorized site editor', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    $server = Server::factory()->ready()->create(['team_id' => $owner->current_team_id]);
    $site = Application::factory()->create(['team_id' => $server->team_id, 'server_id' => $server->id, 'source' => 'template']);
    $source = Yaml::parseFile(database_path('templates/wordpress.yaml'));
    $template = Template::factory()->create(['slug' => 'wordpress']);
    $install = new TemplateInstall;
    $install->forceFill([
        'application_id' => $site->id, 'team_id' => $server->team_id, 'template_id' => $template->id,
        'template_version' => $source['version'], 'compose' => ComposeRenderer::placeholdersToVariables($source['compose']),
    ])->save();
    $url = route('apps.update', $site);
    $viewer = serverMember($server, TeamRole::Viewer);
    $this->actingAs($viewer)->patch($url, ['php_version' => '8.3'])->assertForbidden();
    $this->actingAs($owner)->patch($url, ['php_version' => 'latest', 'php_memory_limit' => '-1'])
        ->assertSessionHasErrors(['php_version', 'php_memory_limit']);
    $this->patch($url, ['php_version' => '8.3', 'php_memory_limit' => '256M'])->assertSessionHasNoErrors();
    expect($site->refresh()->php_version)->toBe('8.3')->and($site->php_memory_limit)->toBe('256M');
    $this->patch($url, ['php_version' => null, 'php_memory_limit' => null])->assertSessionHasNoErrors();
    expect($site->refresh()->php_version)->toBeNull()->and($site->php_memory_limit)->toBeNull();
});
