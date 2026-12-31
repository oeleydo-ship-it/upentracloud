<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Marketplace\Models\Template;
use App\Domains\Marketplace\Models\TemplateInstall;
use App\Domains\Marketplace\Services\ComposeRenderer;
use App\Domains\Marketplace\Services\ComposeValidator;
use App\Domains\Servers\Models\Server;
use App\Models\User;
use Symfony\Component\Yaml\Yaml;

/** @return array<string, mixed> */
function twentyTemplate(): array
{
    return Yaml::parseFile(database_path('templates/twenty.yaml'));
}

/** @return array<string, mixed> */
function twentyCompose(): array
{
    return Yaml::parse(twentyTemplate()['compose']);
}

it('passes the compose safety checks', function () {
    $template = twentyTemplate();
    $variables = array_map(fn (array $v) => [
        'key' => $v['key'], 'label' => $v['label'], 'default' => $v['default'] ?? null,
        'required' => (bool) ($v['required'] ?? false), 'generate' => $v['generate'] ?? 'none',
    ], $template['environment_variables']);

    expect((new ComposeValidator)->errors($template['compose'], $variables, (int) $template['web_port']))->toBe([]);
});

it('provides the vector extension for Twenty migrations on PostgreSQL 16', function () {
    $db = twentyCompose()['services']['db'];
    expect($db['image'])->toMatch('/^pgvector\/pgvector:\d+\.\d+\.\d+-pg16$/')
        ->and($db['volumes'])->toContain('db_data:/var/lib/postgresql/data');
});

it('gives the server a docker-data volume, so its entrypoint can record that setup ran', function () {
    // Twenty's entrypoint runs under `set -e` and ends its first-run setup with
    // `touch /app/docker-data/db_status`. Without the mount the touch fails, the
    // container exits before starting the web server, and it restarts forever.
    $compose = twentyCompose();

    expect($compose['services']['server']['volumes'])->toContain('docker_data:/app/docker-data')
        ->and($compose['volumes'])->toHaveKey('docker_data');
});

it('hands both server volumes to the image user before the server starts', function () {
    $compose = twentyCompose();
    $init = $compose['services']['volume-permissions'];

    expect($init['user'])->toBe('root')
        ->and($init['volumes'])->toContain('docker_data:/data/docker-data', 'server_local_data:/data/local-storage')
        ->and(implode(' ', (array) $init['command']))->toContain('chown -R 1000:1000')
        ->and($compose['services']['server']['depends_on']['volume-permissions']['condition'])->toBe('service_completed_successfully');
});

it('runs the background worker without repeating migrations', function () {
    $worker = twentyCompose()['services']['worker'];

    expect($worker['image'])->toBe(twentyCompose()['services']['server']['image'])
        ->and($worker['command'])->toBe(['yarn', 'worker:prod'])
        ->and($worker['environment']['DISABLE_DB_MIGRATIONS'])->toBe('true')
        ->and($worker)->not->toHaveKey('ports');
});

it('health-checks the database it actually created', function () {
    // pg_isready -U twenty alone connects to a "twenty" database, which doesn't exist,
    // and floods the postgres log with FATAL lines every interval.
    expect(twentyCompose()['services']['db']['healthcheck']['test'])->toContain('pg_isready -U twenty -d default');
});

it('pushes the fixed compose to an existing twenty template and its installs', function () {
    $broken = "services:\n  server:\n    image: twentycrm/twenty:v0.40.0\n";
    $template = Template::factory()->create(['slug' => 'twenty', 'docker_template' => $broken]);

    $user = User::factory()->withPersonalTeam()->create();
    $server = Server::factory()->create(['team_id' => $user->current_team_id]);
    $makeInstall = function (string $compose) use ($template, $user, $server): TemplateInstall {
        $app = Application::factory()->create(['team_id' => $user->current_team_id, 'server_id' => $server->id]);

        return TemplateInstall::withoutTeamScope()->forceCreate([
            'team_id' => $user->current_team_id, 'application_id' => $app->id,
            'template_id' => $template->id, 'template_version' => '0.40.0', 'compose' => $compose,
        ]);
    };
    $stale = $makeInstall($broken);
    $alreadyFixed = $makeInstall("services:\n  server:\n    volumes:\n      - docker_data:/app/docker-data\n");

    (require database_path('migrations/2026_11_30_000000_fix_twenty_template_docker_data_volume.php'))->up();

    expect($template->fresh()->docker_template)->toBe(twentyTemplate()['compose'])
        ->and($stale->fresh()->compose)->toBe(ComposeRenderer::placeholdersToVariables(twentyTemplate()['compose']))
        ->and($stale->fresh()->compose)->toContain('${DB_PASSWORD}')
        ->and($alreadyFixed->fresh()->compose)->toBe("services:\n  server:\n    volumes:\n      - docker_data:/app/docker-data\n");
});
