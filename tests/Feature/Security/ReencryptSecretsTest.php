<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Platform\Console\ReencryptSecretsCommand;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\SshKey;
use App\Models\User;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/** Swap the app key (and the keys still accepted for decrypting) mid-test. */
function useAppKeys(string $key, array $previous = []): void
{
    config(['app.key' => $key, 'app.previous_keys' => $previous]);
    app()->forgetInstance('encrypter');
    Crypt::clearResolvedInstance('encrypter');
}

function newAppKey(): string
{
    return 'base64:'.base64_encode(Encrypter::generateKey('aes-256-cbc'));
}

beforeEach(function () {
    $this->oldKey = newAppKey();
    $this->newKey = newAppKey();
    useAppKeys($this->oldKey);

    // The model makes its own webhook secret on create, so set ours afterwards.
    $this->app1 = Application::factory()->create();
    $this->app1->forceFill(['webhook_secret' => 'hook-secret-123', 'deploy_key_private' => 'deploy-key-456'])->save();
    $this->sshKey = new SshKey;
    $this->sshKey->forceFill([
        'server_id' => Server::factory()->create()->id,
        'public_key' => 'ssh-ed25519 AAAA test',
        'private_key' => 'ssh-private-789',
        'fingerprint' => 'SHA256:test',
    ])->save();
    $this->user = User::factory()->create();
    $this->user->forceFill(['two_factor_secret' => encrypt('TOTPSECRET012')])->save();
});

it('re-encrypts every column under the new key', function () {
    useAppKeys($this->newKey, [$this->oldKey]);

    $this->artisan('upentra:reencrypt-secrets')
        ->expectsOutputToContain('Re-encrypted')
        ->doesntExpectOutputToContain('hook-secret-123')
        ->doesntExpectOutputToContain('ssh-private-789')
        ->assertExitCode(0);

    useAppKeys($this->newKey);

    expect($this->app1->fresh()->webhook_secret)->toBe('hook-secret-123')
        ->and($this->app1->fresh()->deploy_key_private)->toBe('deploy-key-456')
        ->and($this->sshKey->fresh()->private_key)->toBe('ssh-private-789')
        ->and(decrypt($this->user->fresh()->two_factor_secret))->toBe('TOTPSECRET012');
});

it('changes nothing with --dry-run', function () {
    $before = DB::table('ssh_keys')->where('id', $this->sshKey->id)->value('private_key');
    useAppKeys($this->newKey, [$this->oldKey]);

    $this->artisan('upentra:reencrypt-secrets', ['--dry-run' => true])->assertExitCode(0);

    expect(DB::table('ssh_keys')->where('id', $this->sshKey->id)->value('private_key'))->toBe($before);
});

it('skips and reports rows it cannot decrypt', function () {
    DB::table('ssh_keys')->where('id', $this->sshKey->id)->update(['private_key' => 'not-a-payload']);
    useAppKeys($this->newKey, [$this->oldKey]);

    $this->artisan('upentra:reencrypt-secrets')
        ->expectsOutputToContain("SshKey #{$this->sshKey->id}")
        ->assertExitCode(1);

    useAppKeys($this->newKey);
    expect(DB::table('ssh_keys')->where('id', $this->sshKey->id)->value('private_key'))->toBe('not-a-payload')
        ->and($this->app1->fresh()->webhook_secret)->toBe('hook-secret-123');
});

it('covers every encrypted cast in app/', function () {
    $listed = collect(ReencryptSecretsCommand::COLUMNS)
        ->flatMap(fn (array $columns, string $model) => collect(array_keys($columns))->map(fn ($c) => class_basename($model).'.'.$c));

    $found = collect(File::allFiles(app_path()))
        ->filter(fn ($file) => $file->getExtension() === 'php')
        ->flatMap(function ($file) {
            preg_match_all("/'(\w+)'\s*=>\s*'encrypted(?::\w+)?'/", $file->getContents(), $m);

            return collect($m[1])->map(fn ($column) => $file->getFilenameWithoutExtension().'.'.$column);
        });

    expect($found)->not->toBeEmpty()
        ->and($found->diff($listed)->values()->all())->toBe([]);
});
