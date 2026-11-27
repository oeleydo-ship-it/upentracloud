<?php

declare(strict_types=1);

use App\Domains\Providers\Drivers\FakeProvider;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Exceptions\ProviderRateLimited;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Provisioning\Exceptions\ProvisioningFailed;
use App\Domains\Provisioning\ProvisioningPipeline;
use App\Domains\Provisioning\Steps\CreateProviderServer;
use App\Domains\Provisioning\Steps\WaitForSsh;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Enums\ServerTaskStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerEvent;
use App\Domains\Servers\Models\ServerTask;
use App\Domains\Servers\Models\SshKey;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\KeyGenerator;
use App\Domains\Ssh\Services\PhpseclibSshService;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Models\Team;
use Illuminate\Support\Facades\Cache;

function providerServer(array $attributes = []): Server
{
    $team = Team::factory()->create();
    $account = ProviderAccount::query()->create([
        'team_id' => $team->id, 'type' => ProviderType::Fake, 'name' => 'Fake', 'credentials' => ['token' => 't'],
    ]);
    $server = Server::factory()->create([
        'team_id' => $team->id,
        'provider_account_id' => $account->id,
        ...$attributes,
    ]);
    $pair = (new KeyGenerator)->ed25519('upentra '.$server->name);
    SshKey::query()->create([
        'server_id' => $server->id,
        'public_key' => $pair['public'],
        'private_key' => $pair['private'],
        'fingerprint' => $pair['fingerprint'],
    ]);

    return $server;
}

function statuses(Server $server): array
{
    return ServerEvent::query()->where('server_id', $server->id)->orderBy('id')->pluck('to_status')->all();
}

beforeEach(fn () => $this->ssh = FakeSshService::install());

it('takes an own-provider server from pending to ready', function () {
    $server = providerServer();

    app(ProvisioningPipeline::class)->start($server);

    $server = Server::withoutTeamScope()->findOrFail($server->id);
    expect($server->status)->toBe(ServerStatus::Ready)
        ->and($server->ipv4)->toBe(FakeProvider::IPV4)
        ->and($server->provider_server_id)->not->toBeNull()
        ->and($server->agent_token_hash)->toHaveLength(64)
        ->and($server->provisioned_at)->not->toBeNull()
        ->and(statuses($server))->toBe(['creating', 'waiting_for_ip', 'connecting', 'provisioning', 'ready']);

    $this->ssh->assertRanScriptContaining("echo '::step:: system'");
    $this->ssh->assertRanScriptContaining('upentra-agent.timer');
    expect(ServerTask::query()->where('server_id', $server->id)->pluck('name')->all())
        ->toBe(['Provision server', 'Install metrics agent']);
});

it('sends the server key to the provider through cloud-init', function () {
    $server = providerServer();

    app(ProvisioningPipeline::class)->start($server);

    expect(app(FakeProvider::class)->lastUserData())->toContain(json_encode($server->sshKey?->public_key, JSON_UNESCAPED_SLASHES));
});

it('never creates a second VM when the create step runs again', function () {
    $server = providerServer(['status' => ServerStatus::Creating, 'provider_server_id' => 'already-there']);
    $fake = app(FakeProvider::class);

    (new CreateProviderServer($server->id))->handle();

    expect($fake->createCalls())->toBe(0)
        ->and(Server::withoutTeamScope()->findOrFail($server->id)->status)->toBe(ServerStatus::WaitingForIp);
});

it('waits and retries when the provider rate limits', function () {
    $server = providerServer();
    app(FakeProvider::class)->failNextCreate(new ProviderRateLimited('Slow down', 12));

    $job = (new CreateProviderServer($server->id))->withFakeQueueInteractions();
    $job->handle();

    $job->assertReleased(delay: 12);
    expect(Server::withoutTeamScope()->findOrFail($server->id)->status)->toBe(ServerStatus::Creating);
});

it('fails at the provisioning step, keeps the output, and retries from there', function () {
    $server = providerServer();
    $this->ssh->respondTo('/::step:: system/', new CommandResult(100, "E: Unable to locate package nginx\n", false));

    // A final failure fails the job immediately (no retries) and stops the chain.
    app(ProvisioningPipeline::class)->start($server);

    $server = Server::withoutTeamScope()->findOrFail($server->id);
    $task = ServerTask::query()->where('server_id', $server->id)->sole();
    expect($server->status)->toBe(ServerStatus::Failed)
        ->and($server->failed_step)->toBe('run-provisioning-script')
        ->and($server->failure_reason)->toBe('The provisioning script stopped with exit code 100. Check the output, then retry.')
        ->and($task->status)->toBe(ServerTaskStatus::Failed)
        ->and($task->exit_code)->toBe(100)
        ->and($task->output)->toContain('Unable to locate package nginx');

    $this->ssh = FakeSshService::install();
    app(ProvisioningPipeline::class)->retry($server);

    $server = Server::withoutTeamScope()->findOrFail($server->id);
    expect($server->status)->toBe(ServerStatus::Ready)
        ->and($server->failed_step)->toBeNull()
        ->and(app(FakeProvider::class)->createCalls())->toBe(1);
});

it('starts BYO servers at the SSH check', function () {
    $server = providerServer(['mode' => 'byo', 'provider_type' => null, 'provider_account_id' => null, 'ipv4' => '198.51.100.7', 'status' => ServerStatus::Connecting]);

    app(ProvisioningPipeline::class)->start($server);

    expect(Server::withoutTeamScope()->findOrFail($server->id)->status)->toBe(ServerStatus::Ready)
        ->and(app(FakeProvider::class)->createCalls())->toBe(0)
        ->and(statuses($server))->toBe(['provisioning', 'ready']);
});

it('fails with a clear reason when SSH never answers', function () {
    $server = providerServer(['status' => ServerStatus::Connecting, 'ipv4' => '198.51.100.7']);
    ServerEvent::query()->forceCreate(['server_id' => $server->id, 'from_status' => 'waiting_for_ip', 'to_status' => 'connecting', 'created_at' => now()->subMinutes(6)]);
    $this->ssh->failConnections();

    $job = (new WaitForSsh($server->id))->withFakeQueueInteractions();
    $job->handle();

    $job->assertFailed();
    $job->failed(new ProvisioningFailed('x'));

    expect(Server::withoutTeamScope()->findOrFail($server->id)->failed_step)->toBe('wait-for-ssh');
});

it('lists the steps a server goes through', function () {
    expect(app(ProvisioningPipeline::class)->stepsFor(providerServer()))
        ->toBe(['create-provider-server', 'wait-for-server-active', 'wait-for-ssh', 'run-provisioning-script', 'install-agent', 'mark-server-ready'])
        ->and(app(ProvisioningPipeline::class)->stepsFor(providerServer(['mode' => 'byo'])))
        ->toBe(['wait-for-ssh', 'run-provisioning-script', 'install-agent', 'mark-server-ready']);
});

it('clears a stale SSH script lock when retrying a failed server', function () {
    $server = providerServer(['status' => ServerStatus::Failed, 'failed_step' => 'run-provisioning-script']);
    $lockKey = PhpseclibSshService::scriptLockKey($server->id);
    expect(Cache::lock($lockKey, 3560)->get())->toBeTrue();

    app(ProvisioningPipeline::class)->retry($server);

    expect(Server::withoutTeamScope()->findOrFail($server->id)->status)->toBe(ServerStatus::Ready)
        ->and(Cache::lock($lockKey, 60)->get())->toBeTrue();
});
