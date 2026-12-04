<?php

declare(strict_types=1);

namespace App\Domains\Servers\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Providers\Contracts\RestoresSnapshots;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Exceptions\ProviderException;
use App\Domains\Providers\ProviderManager;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerSnapshot;
use App\Domains\Shared\Support\Shell;
use App\Domains\Ssh\Contracts\SshService;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Puts a server back to one of its snapshots. Cloud servers are rebuilt from the provider's
 * snapshot image, which replaces the whole disk. Custom servers get their archived Nginx
 * config and app files extracted back in place; their SSH settings are left alone, so the
 * restore can't lock Upentra or the owner out.
 */
final class RestoreServerSnapshot
{
    /** Providers whose drivers implement RestoresSnapshots. */
    public const PROVIDERS = [ProviderType::DigitalOcean, ProviderType::Hetzner, ProviderType::Fake];

    public function __construct(
        private readonly ProviderManager $providers,
        private readonly SshService $ssh,
        private readonly AuditLogger $audit,
    ) {}

    public static function supports(Server $server): bool
    {
        return ! self::replacesDisk($server) || in_array($server->provider_type, self::PROVIDERS, true);
    }

    /** @throws ValidationException */
    public function handle(ServerSnapshot $snapshot, string $confirm): void
    {
        $server = $snapshot->server;

        if ($confirm !== $server->name) {
            $this->fail("Type {$server->name} to confirm.");
        }

        if ($server->status !== ServerStatus::Ready) {
            $this->fail("{$server->name} must be ready before it can be restored.");
        }

        self::replacesDisk($server) ? $this->restoreAtProvider($server, $snapshot) : $this->restoreArchive($server, $snapshot);

        $this->audit->record('server.snapshot_restored', $server, ['snapshot' => $snapshot->name]);
    }

    /** True when the restore rebuilds the whole disk at the provider; false for a file archive. */
    public static function replacesDisk(Server $server): bool
    {
        return $server->mode !== ServerMode::Byo && $server->provider_server_id !== null && $server->provider_account_id !== null;
    }

    private function restoreAtProvider(Server $server, ServerSnapshot $snapshot): void
    {
        $label = $server->provider_type?->label() ?? 'The provider';
        $account = $server->providerAccount;

        if ($account === null) {
            $this->fail("{$server->name}'s {$label} account isn't connected anymore.");
        }

        $driver = $this->providers->for($account);

        if (! $driver instanceof RestoresSnapshots) {
            $this->fail("Restoring snapshots isn't available for {$label} yet.");
        }

        try {
            $found = $driver->restoreSnapshot((string) $server->provider_server_id, $snapshot->name);
        } catch (ProviderException $e) {
            $this->fail("Restore failed: {$e->getMessage()}");
        }

        if (! $found) {
            $this->fail("{$label} doesn't have the snapshot {$snapshot->name} anymore.");
        }
    }

    private function restoreArchive(Server $server, ServerSnapshot $snapshot): void
    {
        $archive = Shell::quote($snapshot->archivePath());
        $command = "test -f {$archive} || exit 3; tar -xzf {$archive} -C / --exclude=etc/ssh && nginx -t && systemctl reload nginx";

        try {
            $result = $this->ssh->execute($server, $command, timeout: 600);
        } catch (Throwable $e) {
            $this->fail("Couldn't reach {$server->name}: {$e->getMessage()}");
        }

        if ($result->exitCode === 3) {
            $this->fail("The backup archive isn't on {$server->name} anymore.");
        }

        if ($result->exitCode !== 0) {
            $this->fail("Restore failed on {$server->name} (exit code {$result->exitCode}).");
        }
    }

    /** @throws ValidationException */
    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['confirm' => $message]);
    }
}
