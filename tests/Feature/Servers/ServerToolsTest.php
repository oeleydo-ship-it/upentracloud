<?php

declare(strict_types=1);

use App\Domains\Audit\Models\AuditLog;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Jobs\InstallPhpExtension;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Tools\CommandTerminal;
use App\Domains\Servers\Tools\FileManager;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    confirmedIdentity(); // these tests are about other things than the step-up check
    $this->ssh = FakeSshService::install();
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->server = Server::factory()->ready()->create(['team_id' => $this->owner->current_team_id, 'name' => 'web-1']);
    $this->tools = fn (string $name, array $params = []) => route("servers.tools.{$name}", ['server' => $this->server->ulid, ...$params]);
});

/** readlink -m answers with $real for $path. */
function resolvesTo(FakeSshService $ssh, string $path, string $real): void
{
    $ssh->respondTo('/^readlink -m -- '.preg_quote("'".$path."'", '/').'$/', new CommandResult(0, $real."\n", false));
}

/* ----------------------------------------------------------------- page */

it('renders the tools page with what the member may do', function () {
    $this->actingAs($this->owner)->get(($this->tools)('show', ['tab' => 'php']))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('servers/tools')
            ->where('tab', 'php')
            ->where('can.manage', true)
            ->where('terminalCwd', '/root')
            ->has('roots', count(FileManager::ROOTS)));

    $viewer = serverMember($this->server, TeamRole::Viewer);
    $this->actingAs($viewer)->get(($this->tools)('show'))
        ->assertInertia(fn (Assert $page) => $page->where('can.manage', false)->where('terminalCwd', null));
});

/* ---------------------------------------------------------------- files */

it('lists a folder inside the roots and refuses anything that resolves outside', function () {
    resolvesTo($this->ssh, '/home/upentra/apps', '/home/upentra/apps');
    $this->ssh->respondTo('/find \. -mindepth 1/', new CommandResult(0, "d\t4096\t1764500000.0\t755\tupentra\tshop\0f\t12\t1764500000.0\t644\tupentra\tREADME.md\0", false));

    $this->actingAs($this->owner)->getJson(($this->tools)('files', ['path' => '/home/upentra/apps']))->assertOk()
        ->assertJsonPath('path', '/home/upentra/apps')
        ->assertJsonPath('writable', true)
        ->assertJsonPath('entries.0.name', 'shop')
        ->assertJsonPath('entries.0.type', 'dir')
        ->assertJsonPath('entries.1.size', 12);

    // A symlink (or ../) that lands outside the roots is refused before anything is read.
    resolvesTo($this->ssh, '/home/upentra/escape', '/etc');
    $this->actingAs($this->owner)->getJson(($this->tools)('files.read', ['path' => '/home/upentra/escape']))
        ->assertStatus(422)->assertJsonPath('error', 'That path is outside the folders you can open here.');

    $this->actingAs($this->owner)->getJson(($this->tools)('files', ['path' => 'relative/path']))
        ->assertStatus(422)->assertJsonPath('error', 'Use an absolute path.');
});

it('writes files under /home/upentra only and records it', function () {
    resolvesTo($this->ssh, '/home/upentra/apps/shop/.env', '/home/upentra/apps/shop/shared/.env');
    $this->ssh->respondTo('/if \[ -d .*then echo dir/', new CommandResult(0, "file\n", false));

    $this->actingAs($this->owner)->putJson(($this->tools)('files.write'), ['path' => '/home/upentra/apps/shop/.env', 'content' => "APP_ENV=production\n"])
        ->assertOk()->assertJsonPath('path', '/home/upentra/apps/shop/shared/.env');

    expect($this->ssh->files['/home/upentra/apps/shop/shared/.env'])->toBe("APP_ENV=production\n")
        ->and(AuditLog::query()->where('action', 'server.file_written')->exists())->toBeTrue();

    resolvesTo($this->ssh, '/etc/nginx/nginx.conf', '/etc/nginx/nginx.conf');
    $this->actingAs($this->owner)->putJson(($this->tools)('files.write'), ['path' => '/etc/nginx/nginx.conf', 'content' => 'x'])
        ->assertStatus(422)->assertJsonPath('error', '/etc/nginx is read-only here: Upentra manages the files in it.');
});

it('uploads into a folder and protects app folders from deletion', function () {
    resolvesTo($this->ssh, '/home/upentra/apps/shop/public/logo.png', '/home/upentra/apps/shop/public/logo.png');
    $this->ssh->respondTo('/if \[ -d .*then echo dir/', new CommandResult(0, "new\n", false));

    $this->actingAs($this->owner)->post(($this->tools)('files.upload'), [
        'directory' => '/home/upentra/apps/shop/public',
        'file' => UploadedFile::fake()->createWithContent('logo.png', 'PNGDATA'),
    ], ['Accept' => 'application/json'])->assertOk();
    expect($this->ssh->files['/home/upentra/apps/shop/public/logo.png'])->toBe('PNGDATA');
    $this->ssh->assertRan("chown upentra:upentra '/home/upentra/apps/shop/public/logo.png'");

    resolvesTo($this->ssh, '/home/upentra/apps/shop', '/home/upentra/apps/shop');
    $this->actingAs($this->owner)->deleteJson(($this->tools)('files.delete'), ['path' => '/home/upentra/apps/shop', 'recursive' => true])
        ->assertStatus(422)->assertJsonPath('error', '/home/upentra/apps/shop is protected: Upentra needs it.');
});

it('keeps files away from operators, viewers and other teams', function () {
    foreach ([TeamRole::Operator, TeamRole::Viewer, TeamRole::Developer] as $role) {
        $member = serverMember($this->server, $role);
        $this->actingAs($member)->getJson(($this->tools)('files', ['path' => '/home/upentra']))->assertForbidden();
        $this->actingAs($member)->postJson(($this->tools)('terminal'), ['command' => 'id'])->assertForbidden();
    }

    $stranger = User::factory()->withPersonalTeam()->create();
    $this->actingAs($stranger)->getJson(($this->tools)('files', ['path' => '/home/upentra']))->assertNotFound();
    expect($this->ssh->commands)->toBeEmpty();
});

/* ------------------------------------------------------------- terminal */

it('runs terminal commands, keeps the directory and audits them', function () {
    $this->ssh->respondTo('/whoami/', new CommandResult(0, "root\n__UPENTRA_CWD__/var/www\n", false));

    $this->actingAs($this->owner)->postJson(($this->tools)('terminal'), ['command' => 'cd /var/www && whoami'])->assertOk()
        ->assertJsonPath('output', 'root')
        ->assertJsonPath('cwd', '/var/www');

    expect(Cache::get(CommandTerminal::cwdKey($this->server, $this->owner)))->toBe('/var/www')
        ->and(AuditLog::query()->where('action', 'server.terminal_command')->first()->changes)->toBe(['command' => 'cd /var/www && whoami']);
    // The first command starts in /root (quoted inside bash -c).
    expect(collect($this->ssh->commands)->last()['command'])->toStartWith('bash -c ')->toContain('/root');
});

it('refuses tools on a server that is not ready', function () {
    $this->server->forceFill(['status' => ServerStatus::Offline])->save();

    $this->actingAs($this->owner)->postJson(($this->tools)('terminal'), ['command' => 'id'])
        ->assertStatus(422)->assertJsonPath('error', 'web-1 is not ready.');
});

/* ------------------------------------------------------------------ php */

it('reads PHP state, validates settings and queues allowlisted extensions', function () {
    Queue::fake();
    $this->ssh->respondTo('/PHP_MISSING/', new CommandResult(0, implode("\n", [
        'VERSION:8.4.3', 'EXT:Core', 'EXT:redis', 'EXT:mbstring', 'INI:memory_limit=256M', 'INI:upload_max_filesize=64M', 'OVR:memory_limit = 256M',
    ])."\n", false));

    $this->actingAs($this->owner)->getJson(($this->tools)('php'))->assertOk()
        ->assertJsonPath('version', '8.4.3')
        ->assertJsonPath('extensions', ['core', 'mbstring', 'redis'])
        ->assertJsonPath('settings.memory_limit', '256M')
        ->assertJsonPath('override.memory_limit', '256M');

    $this->actingAs($this->owner)->putJson(($this->tools)('php.settings'), ['memory_limit' => '512M; rm -rf /'])->assertUnprocessable();

    $this->ssh->respondTo('/php-fpm8\.4 -t/', new CommandResult(0, "configuration file test is successful\nUPENTRA_OK\n", false));
    $this->actingAs($this->owner)->putJson(($this->tools)('php.settings'), ['memory_limit' => '512M', 'max_execution_time' => '120'])
        ->assertOk()->assertJsonPath('saved.memory_limit', '512M');

    $this->actingAs($this->owner)->postJson(($this->tools)('php.extensions'), ['extension' => 'evil; reboot'])->assertUnprocessable();
    $this->actingAs($this->owner)->postJson(($this->tools)('php.extensions'), ['extension' => 'imagick'])->assertOk();
    Queue::assertPushed(InstallPhpExtension::class, fn (InstallPhpExtension $job) => $job->extension === 'imagick');
});

it('reports when PHP-FPM rejects new settings', function () {
    $this->ssh->respondTo('/php-fpm8\.4 -t/', new CommandResult(1, "ERROR: bad value\nUPENTRA_RESTORED\n", false));

    $this->actingAs($this->owner)->putJson(($this->tools)('php.settings'), ['memory_limit' => '512M'])
        ->assertStatus(422)->assertJsonPath('error', fn (string $e) => str_starts_with($e, 'PHP-FPM rejected the settings'));
});

/* --------------------------------------------------------------- docker */

it('lists docker state and lets operators restart but not remove containers', function () {
    $this->ssh->respondTo('/DOCKER_MISSING/', new CommandResult(0, implode("\n", [
        'C:{"ID":"abc123def456789","Names":"n8n-app-1","Image":"n8nio/n8n","State":"running","Status":"Up 2 hours","Ports":"127.0.0.1:5678->5678/tcp","CreatedAt":"2026-11-30","Labels":"com.docker.compose.project=n8n-app,x=y"}',
        'I:{"ID":"sha256:1","Repository":"n8nio/n8n","Tag":"latest","Size":"500MB","CreatedSince":"2 days ago"}',
        'V:{"Name":"n8n_data","Driver":"local"}',
        'D:{"Type":"Images","TotalCount":"1","Active":"1","Size":"500MB","Reclaimable":"0B"}',
    ])."\n", false));

    $operator = serverMember($this->server, TeamRole::Operator);
    $this->actingAs($operator)->getJson(($this->tools)('docker'))->assertOk()
        ->assertJsonPath('containers.0.id', 'abc123def456')
        ->assertJsonPath('containers.0.project', 'n8n-app')
        ->assertJsonPath('images.0.repository', 'n8nio/n8n')
        ->assertJsonPath('volumes.0.name', 'n8n_data')
        ->assertJsonPath('disk.0.type', 'Images');

    $this->actingAs($operator)->postJson(($this->tools)('docker.container', ['container' => 'n8n-app-1', 'action' => 'restart']))->assertOk();
    $this->ssh->assertRan("docker restart 'n8n-app-1'");
    $this->actingAs($operator)->postJson(($this->tools)('docker.container', ['container' => 'n8n-app-1', 'action' => 'remove']))->assertForbidden();
    $this->actingAs($operator)->postJson(($this->tools)('docker.prune', ['what' => 'images']))->assertForbidden();

    $this->actingAs($this->owner)->postJson(($this->tools)('docker.prune', ['what' => 'images']))->assertOk();
    $this->ssh->assertRan('docker image prune -f');
    $this->actingAs($this->owner)->postJson(route('servers.tools.docker.container', ['server' => $this->server->ulid, 'container' => 'bad;name', 'action' => 'stop']))
        ->assertStatus(422);
});
