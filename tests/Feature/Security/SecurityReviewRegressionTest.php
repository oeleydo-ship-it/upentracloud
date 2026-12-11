<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Models\EnvironmentVariable;
use App\Domains\Databases\Enums\DatabaseEngine;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Jobs\RunDeployment;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Deployments\Support\SecretRedactor;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\TerminalSession;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;

it('blocks cross-team server operations including php inventory, install, reboot, and database backup', function (): void {
    FakeSshService::install();

    $ownerA = User::factory()->create();
    $teamA = Team::factory()->create(['owner_id' => $ownerA->id]);
    $ownerA->forceFill(['current_team_id' => $teamA->id])->save();
    $serverA = Server::factory()->for($teamA)->create(['status' => ServerStatus::Ready]);
    $dbA = DatabaseInstance::factory()->for($teamA)->for($serverA)->create([
        'name' => 'team_a_db',
        'engine' => DatabaseEngine::MySql,
    ]);

    $ownerB = User::factory()->create();
    $teamB = Team::factory()->create(['owner_id' => $ownerB->id]);
    $ownerB->forceFill(['current_team_id' => $teamB->id])->save();

    $this->actingAs($ownerB)->postJson("/servers/{$serverA->ulid}/php/inventory")->assertNotFound();
    $this->actingAs($ownerB)->post("/servers/{$serverA->ulid}/php/install", ['version' => '8.2'])->assertNotFound();
    $this->actingAs($ownerB)->post("/servers/{$serverA->ulid}/reboot")->assertNotFound();
    $this->actingAs($ownerB)->postJson("/servers/{$serverA->ulid}/databases/{$dbA->ulid}/backup")->assertNotFound();
});

it('revokes terminal session input and destroy access when user loses server manage permission (DEFECT-AUTH-01)', function (): void {
    $owner = User::factory()->create();
    $team = Team::factory()->create(['owner_id' => $owner->id]);
    $admin = User::factory()->create();
    $team->members()->attach($admin, ['role' => TeamRole::Admin->value]);
    $admin->forceFill(['current_team_id' => $team->id])->save();

    $server = Server::factory()->for($team)->create(['status' => ServerStatus::Ready]);
    $session = new TerminalSession;
    $session->forceFill([
        'team_id' => $team->id,
        'server_id' => $server->id,
        'user_id' => $admin->id,
        'status' => 'open',
        'cols' => 80,
        'rows' => 24,
    ])->save();

    // Demote admin to viewer: must no longer be able to send keystrokes or close the session.
    $team->members()->updateExistingPivot($admin->id, ['role' => TeamRole::Viewer->value]);

    $this->actingAs($admin)
        ->postJson("/terminal-sessions/{$session->ulid}/input", ['t' => 'i', 'd' => base64_encode("id\n")])
        ->assertForbidden();

    $this->actingAs($admin)
        ->deleteJson("/terminal-sessions/{$session->ulid}")
        ->assertForbidden();
});

it('forbids moving a server into a project where the caller lacks server management role (DEFECT-AUTH-02)', function (): void {
    $user = User::factory()->create();
    $teamA = Team::factory()->create(['owner_id' => $user->id]);
    $user->forceFill(['current_team_id' => $teamA->id])->save();
    $serverA = Server::factory()->for($teamA)->create(['status' => ServerStatus::Ready]);

    $otherOwner = User::factory()->create();
    $teamB = Team::factory()->create(['owner_id' => $otherOwner->id]);
    $teamB->members()->attach($user, ['role' => TeamRole::Viewer->value]);

    $this->actingAs($user)
        ->post("/servers/{$serverA->ulid}/move-project", ['project' => $teamB->ulid])
        ->assertForbidden();

    expect($serverA->fresh()->team_id)->toBe($teamA->id);
});

it('redacts app-level credentials, short secret env vars, URL-encoded secrets, and failure_reason (DEFECT-LOG-01 & DEFECT-LOG-02)', function (): void {
    $user = User::factory()->create();
    $team = Team::factory()->create(['owner_id' => $user->id]);
    $server = Server::factory()->for($team)->create(['status' => ServerStatus::Ready]);
    $app = Application::factory()->for($team)->for($server)->create([
        'type' => AppType::Laravel,
    ]);
    $app->forceFill([
        'webhook_secret' => 'whsec_super_secret_token_999',
        'deploy_key_private' => '-----BEGIN OPENSSH PRIVATE KEY-----SUPERSECRETKEYDATA',
    ])->save();

    EnvironmentVariable::query()->create([
        'environment_id' => $app->production()->id,
        'key' => 'SHORT_PIN',
        'value' => 's3cr3t',
        'is_secret' => true,
    ]);
    EnvironmentVariable::query()->create([
        'environment_id' => $app->production()->id,
        'key' => 'DB_PASSWORD',
        'value' => 'p@ss/w0rd+secret!',
        'is_secret' => true,
    ]);

    $redactor = SecretRedactor::for($app);
    $raw = 'Error with whsec_super_secret_token_999 and s3cr3t and '.rawurlencode('p@ss/w0rd+secret!').' and -----BEGIN OPENSSH PRIVATE KEY-----SUPERSECRETKEYDATA';
    $masked = $redactor->redact($raw);

    expect($masked)
        ->not->toContain('whsec_super_secret_token_999')
        ->not->toContain('s3cr3t')
        ->not->toContain(rawurlencode('p@ss/w0rd+secret!'))
        ->not->toContain('SUPERSECRETKEYDATA');

    $deployment = Deployment::factory()->for($app)->create([
        'team_id' => $team->id,
        'status' => DeploymentStatus::Deploying,
    ]);

    $job = new RunDeployment($deployment->id);
    $method = new ReflectionMethod($job, 'fail_');
    $method->invoke($job, $deployment, 'Connection failed using p@ss/w0rd+secret! and whsec_super_secret_token_999');

    $deployment->refresh();
    expect($deployment->failure_reason)
        ->not->toContain('p@ss/w0rd+secret!')
        ->not->toContain('whsec_super_secret_token_999')
        ->toContain(SecretRedactor::MASK);
});

it('enforces restrictive credential-file permissions across upload, database backups, prepare, and install-site (DEFECT-PERM-01..03)', function (): void {
    $ssh = FakeSshService::install();
    $ssh->respondTo('/BACKUP:/', new CommandResult(output: 'BACKUP:/var/backups/upentra/databases/shop_db_20261210.sql.gz:4096', exitCode: 0, timedOut: false));

    $user = User::factory()->create();
    $team = Team::factory()->create(['owner_id' => $user->id]);
    $user->forceFill(['current_team_id' => $team->id])->save();
    $server = Server::factory()->for($team)->create(['status' => ServerStatus::Ready]);
    $db = DatabaseInstance::factory()->for($team)->for($server)->create([
        'name' => 'shop_db',
        'engine' => DatabaseEngine::MySql,
    ]);

    $this->actingAs($user)
        ->postJson("/servers/{$server->ulid}/databases/{$db->ulid}/backup")
        ->assertOk();

    $backupCmd = collect($ssh->commands)->pluck('command')->first(fn ($c) => str_contains($c, '/var/backups/upentra/databases'));
    expect($backupCmd)
        ->toContain('install -d -m 700 /var/backups/upentra/databases')
        ->toContain('umask 077')
        ->toContain('chmod 600 "$FILE"');

    $renderer = app(ScriptRenderer::class);
    $prepare = $renderer->render('deploy.prepare', [
        'appPath' => '/home/upentra/apps/demo',
        'envUploads' => ['.env' => '/root/.upentra/uploads/x.env'],
        'keyUpload' => '/root/.upentra/uploads/x.key',
    ]);
    expect($prepare)
        ->toContain('install -o upentra -g upentra -m 600')
        ->not->toContain('-m 644');

    $siteScript = $renderer->render('deploy.install-site', [
        'slug' => 'demo',
        'config' => 'server {}',
        'htpasswd' => base64_encode('admin:hash'),
        'originCertificate' => base64_encode('CERT'),
        'originKey' => base64_encode('KEY'),
    ]);
    expect($siteScript)
        ->toContain('umask 077 && mktemp')
        ->toContain('chmod 600 "$ht_tmp"')
        ->toContain('install -d -m 750 -o root -g www-data /etc/upentra/certs')
        ->toContain('install -m 600 -o root -g root "$key_tmp" /etc/upentra/certs/cloudflare-origin.key');

    $sshSource = file_get_contents(base_path('app/Domains/Ssh/Services/PhpseclibSshService.php'));
    expect($sshSource)
        ->toContain('$sftp->chmod(0600, $remotePath)')
        ->toContain("umask 077 && printf '%s'");
});
