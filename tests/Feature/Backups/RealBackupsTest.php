<?php

declare(strict_types=1);

use App\Domains\Backups\Jobs\RestoreBackupJob;
use App\Domains\Backups\Jobs\RunBackupJob;
use App\Domains\Backups\Jobs\RunScheduledBackups;
use App\Domains\Backups\Models\Backup;
use App\Domains\Backups\Models\BackupDestination;
use App\Domains\Backups\Models\BackupSchedule;
use App\Domains\Backups\Services\S3Location;
use App\Domains\Databases\Enums\DatabaseEngine;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Databases\Models\DatabaseUser;
use App\Domains\Domains\Services\FakeDnsResolver;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

const R2_ENDPOINT = 'https://acct123.r2.cloudflarestorage.com';
const ARCHIVE_MD5 = '0123456789abcdef0123456789abcdef';
const ARCHIVE_SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

beforeEach(function () {
    Date::setTestNow('2026-11-30 12:00:00');
    $this->ssh = FakeSshService::install();
    FakeDnsResolver::install()->set('acct123.r2.cloudflarestorage.com', ['104.18.0.10']);
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->teamId = $this->owner->current_team_id;
    $this->server = Server::factory()->ready()->create(['team_id' => $this->teamId]);
    $this->database = DatabaseInstance::factory()->create(['server_id' => $this->server->id, 'name' => 'shop_db']);
    $this->destination = BackupDestination::withoutTeamScope()->create([
        'team_id' => $this->teamId, 'name' => 'R2', 'driver' => 'r2', 'bucket' => 'backups',
        'endpoint' => R2_ENDPOINT, 'credentials' => ['access_key' => 'AKID', 'secret_key' => 'SECRET"KEY'],
    ]);
    $this->schedule = BackupSchedule::withoutTeamScope()->create([
        'team_id' => $this->teamId, 'backup_destination_id' => $this->destination->id, 'server_id' => $this->server->id,
        'database_instance_id' => $this->database->id, 'frequency' => 'daily', 'retention_days' => 7, 'is_active' => true, 'encrypt' => true,
    ]);
});

function uploadedOutput(int $size = 2048, string $md5 = ARCHIVE_MD5): CommandResult
{
    return new CommandResult(0, "UPENTRA_BACKUP size={$size} sha256=".ARCHIVE_SHA." md5={$md5}\n", false);
}

function runBackup(Backup $backup): Backup
{
    app()->call([new RunBackupJob($backup->id), 'handle']);

    return $backup->fresh();
}

/* ---------------------------------------------------------------- location */

it('builds object URLs and signing regions for each provider', function () {
    $make = fn (array $a) => new BackupDestination(['bucket' => 'b', 'region' => null, 'endpoint' => null, ...$a]);

    expect(S3Location::for($make(['driver' => 's3', 'region' => 'eu-west-1']))->objectUrl('a/b c.gz'))->toBe('https://b.s3.eu-west-1.amazonaws.com/a/b%20c.gz')
        ->and(S3Location::for($make(['driver' => 's3', 'bucket' => 'my.bucket']))->objectUrl('k'))->toBe('https://s3.us-east-1.amazonaws.com/my.bucket/k')
        ->and(S3Location::for($make(['driver' => 'r2', 'endpoint' => R2_ENDPOINT]))->region)->toBe('auto')
        ->and(S3Location::for($make(['driver' => 'b2', 'endpoint' => 'https://s3.us-west-004.backblazeb2.com']))->region)->toBe('us-west-004')
        ->and(S3Location::for($make(['driver' => 'b2', 'region' => 'eu-central-003']))->objectUrl('k'))->toBe('https://s3.eu-central-003.backblazeb2.com/b/k');
});

it('derives a Wasabi endpoint from the region and keeps an explicit one', function () {
    $make = fn (array $a) => new BackupDestination(['driver' => 'wasabi', 'bucket' => 'b', 'region' => null, 'endpoint' => null, ...$a]);

    $default = S3Location::for($make([]));
    expect($default->objectUrl('k'))->toBe('https://s3.wasabisys.com/b/k')
        ->and($default->region)->toBe('us-east-1')
        ->and($default->pathStyle)->toBeTrue();

    $eu = S3Location::for($make(['region' => 'eu-central-1']));
    expect($eu->objectUrl('k'))->toBe('https://s3.eu-central-1.wasabisys.com/b/k')
        ->and($eu->region)->toBe('eu-central-1');

    $explicit = S3Location::for($make(['endpoint' => 'https://s3.ap-northeast-1.wasabisys.com/']));
    expect($explicit->objectUrl('k'))->toBe('https://s3.ap-northeast-1.wasabisys.com/b/k')
        ->and($explicit->region)->toBe('ap-northeast-1');
});

/* -------------------------------------------------------------- backup run */

it('dumps, encrypts, uploads and only marks the backup completed after the panel verifies it', function () {
    $this->ssh->respondTo('/UPENTRA_BACKUP/', uploadedOutput());
    Http::fake(['acct123.r2.cloudflarestorage.com/*' => Http::response('', 200, ['Content-Length' => '2048', 'ETag' => '"'.ARCHIVE_MD5.'"'])]);

    $backup = runBackup(RunScheduledBackups::fromSchedule($this->schedule));

    expect($backup->status)->toBe('completed')
        ->and($backup->verified_at)->not->toBeNull()
        ->and($backup->size_bytes)->toBe(2048)
        ->and($backup->checksum_sha256)->toBe(ARCHIVE_SHA)
        ->and($backup->encrypted)->toBeTrue()
        ->and($backup->storage_path)->toBe("upentra/{$this->server->ulid}/db-shop_db/20261130-120000-{$backup->ulid}.sql.gz.enc");

    $script = $this->ssh->scripts[0]['script'];
    expect($script)->toContain('set -euo pipefail')
        ->toContain('mysqldump --protocol=socket -u root --single-transaction --quick --routines --triggers shop_db')
        ->toContain('gzip -t "$ARCHIVE"')
        ->toContain('openssl enc -aes-256-cbc -pbkdf2')
        ->toContain('aws-sigv4 = "aws:amz:auto:s3"')
        ->toContain('user = "AKID:SECRET\"KEY"')
        ->toContain(R2_ENDPOINT.'/backups/upentra/')
        ->toContain($this->destination->fresh()->encryptionKey());
    // Secrets live in heredoc files, never in a command line.
    expect(collect(explode("\n", $script))->filter(fn ($l) => str_starts_with($l, 'curl '))->implode("\n"))->not->toContain('SECRET');

    Http::assertSent(fn (HttpRequest $r) => $r->method() === 'HEAD'
        && str_starts_with($r->header('Authorization')[0], 'AWS4-HMAC-SHA256 Credential=AKID/20261130/auto/s3/aws4_request')
        && $r->hasHeader('x-amz-date', '20261130T120000Z'));
});

it('fails the backup when the bucket copy does not match', function (array $headers, int $status, string $reason) {
    $this->ssh->respondTo('/UPENTRA_BACKUP/', uploadedOutput());
    Http::fake(['acct123.r2.cloudflarestorage.com/*' => Http::response('', $status, $headers)]);

    $backup = runBackup(RunScheduledBackups::fromSchedule($this->schedule));

    expect($backup->status)->toBe('failed')
        ->and($backup->verified_at)->toBeNull()
        ->and($backup->failure_reason)->toContain($reason);
})->with([
    'missing' => [[], 404, 'not found'],
    'wrong size' => [['Content-Length' => '10', 'ETag' => '"'.ARCHIVE_MD5.'"'], 200, 'holds 10 bytes'],
    'wrong md5' => [['Content-Length' => '2048', 'ETag' => '"ffffffffffffffffffffffffffffffff"'], 200, 'MD5'],
    'denied' => [[], 403, 'HTTP 403'],
]);

it('reports the script error when the dump or upload fails on the server', function () {
    $this->ssh->respondTo('/UPENTRA_BACKUP/', new CommandResult(22, "curl: (22) The requested URL returned error: 403\n", false));
    Http::fake();

    $backup = runBackup(RunScheduledBackups::fromSchedule($this->schedule));

    expect($backup->status)->toBe('failed')->and($backup->failure_reason)->toContain('returned error: 403');
    Http::assertNothingSent();
});

it('backs up server files with tar and skips encryption when the schedule says so', function () {
    $this->schedule->forceFill(['database_instance_id' => null, 'encrypt' => false])->save();
    $this->ssh->respondTo('/UPENTRA_BACKUP/', uploadedOutput(4096, 'etag-is-not-an-md5'));
    Http::fake(['*' => Http::response('', 200, ['Content-Length' => '4096', 'ETag' => '"abc-2"'])]);

    $backup = runBackup(RunScheduledBackups::fromSchedule($this->schedule));

    expect($backup->status)->toBe('completed')->and($backup->kind)->toBe('files')
        ->and($backup->storage_path)->toEndWith('.tar.gz');
    expect($this->ssh->scripts[0]['script'])->toContain('tar -czf "$ARCHIVE"')->not->toContain('openssl enc');
});

it('uses pg_dump for Postgres databases', function () {
    $this->database->forceFill(['engine' => DatabaseEngine::PostgreSql])->save();
    $this->ssh->respondTo('/UPENTRA_BACKUP/', uploadedOutput());
    Http::fake(['*' => Http::response('', 200, ['Content-Length' => '2048', 'ETag' => '"'.ARCHIVE_MD5.'"'])]);

    runBackup(RunScheduledBackups::fromSchedule($this->schedule));

    expect($this->ssh->scripts[0]['script'])->toContain('sudo -u postgres pg_dump --clean --if-exists --no-owner shop_db');
});

/* ----------------------------------------------------------------- restore */

function verifiedBackup(object $test, array $attributes = []): Backup
{
    return Backup::withoutTeamScope()->create([
        'team_id' => $test->teamId, 'backup_schedule_id' => $test->schedule->id, 'backup_destination_id' => $test->destination->id,
        'server_id' => $test->server->id, 'database_instance_id' => $test->database->id, 'kind' => 'database', 'encrypted' => true,
        'status' => 'completed', 'storage_path' => 'upentra/x/db-shop_db/a.sql.gz.enc', 'size_bytes' => 2048,
        'checksum_sha256' => ARCHIVE_SHA, 'verified_at' => now(), ...$attributes,
    ]);
}

it('restores a verified backup: checksum check, decrypt, import', function () {
    $backup = verifiedBackup($this);
    $this->ssh->respondTo('/UPENTRA_RESTORE/', new CommandResult(0, "UPENTRA_RESTORE database=ok\n", false));
    Queue::fake();

    $this->actingAs($this->owner)->post(route('backups.restore', $backup->ulid))->assertSessionHasNoErrors();
    expect($backup->fresh()->restore_status)->toBe('queued');
    Queue::assertPushed(RestoreBackupJob::class);

    app()->call([new RestoreBackupJob($backup->id), 'handle']);

    $script = $this->ssh->scripts[0]['script'];
    expect($script)->toContain('sha256sum "$WORK/download"')
        ->toContain("'".ARCHIVE_SHA."'")
        ->toContain('openssl enc -d -aes-256-cbc')
        ->toContain('gunzip -c "$WORK/archive.gz" | mysql --protocol=socket -u root shop_db');
    expect($backup->fresh())->restore_status->toBe('completed')->restore_message->toBe('Database shop_db restored.');
});

it('gives restored PostgreSQL tables back to the database user, so the app can still use them', function () {
    $this->database->forceFill(['engine' => DatabaseEngine::PostgreSql])->save();
    $user = DatabaseUser::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->teamId, 'engine' => DatabaseEngine::PostgreSql, 'username' => 'shop_user']);
    $user->databases()->attach($this->database);
    $this->ssh->respondTo('/UPENTRA_RESTORE/', new CommandResult(0, "UPENTRA_RESTORE database=ok\n", false));

    app()->call([new RestoreBackupJob(verifiedBackup($this)->id), 'handle']);

    $script = $this->ssh->scripts[0]['script'];
    expect(strpos($script, "OWNER TO %I', item.name, 'shop_user'"))->toBeGreaterThan(strpos($script, 'psql -v ON_ERROR_STOP=1 --quiet shop_db'));
});

it('unpacks files backups into a separate directory, never over live files', function () {
    $backup = verifiedBackup($this, ['kind' => 'files', 'database_instance_id' => null, 'encrypted' => false]);
    $this->ssh->respondTo('/UPENTRA_RESTORE/', new CommandResult(0, "UPENTRA_RESTORE files=/var/backups/upentra/restores/{$backup->ulid}\n", false));

    app()->call([new RestoreBackupJob($backup->id), 'handle']);

    expect($this->ssh->scripts[0]['script'])->toContain("-C '/var/backups/upentra/restores/{$backup->ulid}'");
    expect($backup->fresh()->restore_message)->toContain('Live files were not touched');
});

it('records a failed restore with the script error', function () {
    $backup = verifiedBackup($this);
    $this->ssh->respondTo('/UPENTRA_RESTORE/', new CommandResult(3, "UPENTRA_ERROR checksum mismatch: the downloaded archive is not the one that was verified\n", false));

    app()->call([new RestoreBackupJob($backup->id), 'handle']);

    expect($backup->fresh())->restore_status->toBe('failed')->restore_message->toContain('Checksum mismatch');
});

it('refuses to restore unverified or failed backups and blocks viewers', function () {
    $legacy = verifiedBackup($this, ['checksum_sha256' => null, 'verified_at' => null]);
    $this->actingAs($this->owner)->post(route('backups.restore', $legacy->ulid))->assertSessionHasErrors('backup');

    $viewer = serverMember($this->server, TeamRole::Viewer);
    $this->actingAs($viewer)->post(route('backups.restore', verifiedBackup($this)->ulid))->assertForbidden();
});

/* --------------------------------------------------------------- retention */

it('deletes expired archives from the bucket before deleting their rows, and retries failures', function () {
    $old = verifiedBackup($this);
    $old->forceFill(['created_at' => now()->subDays(8)])->save();
    $recent = verifiedBackup($this);
    $recent->forceFill(['created_at' => now()->subDays(2)])->save();
    $this->schedule->forceFill(['last_run_at' => now()])->save();

    Http::fake(['*' => Http::sequence()->push('', 500)->push('', 204)]);
    app()->call([new RunScheduledBackups, 'handle']);
    expect(Backup::withoutTeamScope()->whereKey($old->id)->exists())->toBeTrue();

    app()->call([new RunScheduledBackups, 'handle']);
    expect(Backup::withoutTeamScope()->whereKey($old->id)->exists())->toBeFalse()
        ->and(Backup::withoutTeamScope()->whereKey($recent->id)->exists())->toBeTrue();
    Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/backups/upentra/x/db-shop_db/a.sql.gz.enc'));
});

/* ------------------------------------------------------------ destinations */

it('checks a destination can write and delete before saving it', function () {
    Http::fake(['*' => Http::response('', 200)]);

    $this->actingAs($this->owner)->post(route('backups.destinations.store'), [
        'name' => 'R2 prod', 'driver' => 'r2', 'bucket' => 'prod', 'endpoint' => R2_ENDPOINT,
        'access_key' => 'AK', 'secret_key' => 'SK',
    ])->assertSessionHasNoErrors();

    Http::assertSent(fn (HttpRequest $r) => $r->method() === 'PUT' && str_contains($r->url(), '/prod/upentra-check/'));
    Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE');
    $saved = BackupDestination::withoutTeamScope()->where('name', 'R2 prod')->sole();
    expect($saved->encryption_key)->not->toBeEmpty();
});

it('saves a Wasabi destination, filling the endpoint from the region when it is empty', function () {
    Http::fake(['*' => Http::response('', 200)]);
    FakeDnsResolver::install()->set('s3.wasabisys.com', ['38.27.106.10'])
        ->set('s3.eu-central-1.wasabisys.com', ['130.117.252.10'])
        ->set('s3.eu-west-2.wasabisys.com', ['130.117.252.20']);
    $post = fn (array $a) => $this->actingAs($this->owner)->post(route('backups.destinations.store'), [
        'driver' => 'wasabi', 'bucket' => 'vault', 'access_key' => 'AK', 'secret_key' => 'SK', ...$a,
    ]);

    $post(['name' => 'Wasabi default'])->assertSessionHasNoErrors();
    $post(['name' => 'Wasabi EU', 'region' => 'eu-central-1'])->assertSessionHasNoErrors();
    $post(['name' => 'Wasabi explicit', 'region' => 'eu-central-1', 'endpoint' => 'https://s3.eu-west-2.wasabisys.com/'])->assertSessionHasNoErrors();
    $post(['name' => 'Bad region', 'region' => 'evil.example.com/x'])->assertSessionHasErrors('region');

    $saved = fn (string $name) => BackupDestination::withoutTeamScope()->where('name', $name)->sole();
    expect($saved('Wasabi default')->only(['driver', 'region', 'endpoint']))->toBe(['driver' => 'wasabi', 'region' => 'us-east-1', 'endpoint' => 'https://s3.wasabisys.com'])
        ->and($saved('Wasabi EU')->endpoint)->toBe('https://s3.eu-central-1.wasabisys.com')
        ->and($saved('Wasabi explicit')->endpoint)->toBe('https://s3.eu-west-2.wasabisys.com');
    Http::assertSent(fn (HttpRequest $r) => $r->method() === 'PUT' && str_starts_with($r->url(), 'https://s3.wasabisys.com/vault/upentra-check/'));
    Http::assertSent(fn (HttpRequest $r) => $r->method() === 'PUT' && str_starts_with($r->url(), 'https://s3.eu-central-1.wasabisys.com/vault/upentra-check/')
        && str_contains($r->header('Authorization')[0] ?? '', '/eu-central-1/s3/aws4_request'));
});

it('rejects destinations it cannot write to or that point at private networks', function () {
    Http::fake(['*' => Http::response('<Error><Code>AccessDenied</Code></Error>', 403)]);
    $post = fn (array $a) => $this->actingAs($this->owner)->post(route('backups.destinations.store'), [
        'name' => 'X', 'driver' => 'custom', 'bucket' => 'b', 'access_key' => 'AK', 'secret_key' => 'SK', ...$a,
    ]);

    $post(['endpoint' => R2_ENDPOINT])->assertSessionHasErrors(['access_key' => "Couldn't write to the bucket: Storage rejected PUT with HTTP 403 (AccessDenied)."]);
    $post([])->assertSessionHasErrors('endpoint');
    $post(['endpoint' => 'http://insecure.example.com'])->assertSessionHasErrors('endpoint');
    $post(['endpoint' => 'https://169.254.169.254'])->assertSessionHasErrors(['endpoint' => 'The endpoint host 169.254.169.254 points to a private or reserved address.']);
    FakeDnsResolver::install()->set('minio.internal.test', ['10.0.0.5']);
    $post(['endpoint' => 'https://minio.internal.test'])->assertSessionHasErrors('endpoint');

    expect(BackupDestination::withoutTeamScope()->count())->toBe(1);
});

it('rejects a schedule whose database is on another server', function () {
    $other = Server::factory()->ready()->create(['team_id' => $this->teamId]);

    onBusinessPlan($this->owner->currentTeam);
    $this->actingAs($this->owner)->post(route('backups.schedules.store'), [
        'destination_ulid' => $this->destination->ulid, 'server_ulid' => $other->ulid, 'database_ulid' => $this->database->ulid,
        'frequency' => 'daily', 'retention_days' => 7,
    ])->assertSessionHasErrors('database_ulid');
});
