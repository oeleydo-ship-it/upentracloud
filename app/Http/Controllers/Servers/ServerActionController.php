<?php

declare(strict_types=1);

namespace App\Http\Controllers\Servers;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Monitoring\Actions\UpdateAgent;
use App\Domains\Monitoring\Jobs\CheckSshPort;
use App\Domains\Monitoring\Jobs\ProbeServer;
use App\Domains\Providers\Exceptions\ProviderServerNotFound;
use App\Domains\Providers\ProviderManager;
use App\Domains\Provisioning\ProvisioningPipeline;
use App\Domains\Servers\Actions\DeleteServer;
use App\Domains\Servers\Actions\ServerPower;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerSnapshot;
use App\Domains\Servers\Services\ConnectionDoctor;
use App\Domains\Servers\Services\PhpVersionManager;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Exceptions\SshException;
use App\Domains\Teams\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Throwable;

class ServerActionController extends Controller
{
    public const SERVICES = [
        'nginx' => 'nginx',
        'php' => 'php8.4-fpm',
        'mysql' => 'mysql',
        'redis' => 'redis-server',
        'supervisor' => 'supervisor',
        'docker' => 'docker',
    ];

    public const LOG_PATHS = [
        'nginx_error' => '/var/log/nginx/error.log',
        'nginx_access' => '/var/log/nginx/access.log',
        'php_fpm' => '/var/log/php8.4-fpm.log',
        'mysql' => '/var/log/mysql/error.log',
        'syslog' => '/var/log/syslog',
    ];

    public function reboot(Server $server, ServerPower $power): RedirectResponse
    {
        Gate::authorize('operate', $server);
        $power->reboot($server);

        return $this->done("{$server->name} is rebooting.");
    }

    public function powerOff(Server $server, ServerPower $power): RedirectResponse
    {
        Gate::authorize('operate', $server);
        $power->powerOff($server);

        return $this->done("{$server->name} is powered off.");
    }

    public function powerOn(Server $server, ServerPower $power): RedirectResponse
    {
        Gate::authorize('operate', $server);
        $power->powerOn($server);

        return $this->done("{$server->name} is starting.");
    }

    public function retry(Server $server, ProvisioningPipeline $pipeline, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('manage', $server);

        if ($server->status !== ServerStatus::Failed) {
            throw ValidationException::withMessages(['server' => 'Only a failed server can be retried.']);
        }

        // Only setup steps can be retried; a failed delete must not re-provision a live server.
        if (! in_array($server->failed_step, $pipeline->stepsFor($server), true)) {
            throw ValidationException::withMessages(['server' => $server->failed_step === 'delete'
                ? 'Deleting this server failed. Delete it again to finish removing it.'
                : "This server can't be retried. Delete it and add it again."]);
        }

        $pipeline->retry($server);
        $audit->record('server.provisioning_retried', $server, ['step' => $server->failed_step]);

        return $this->done('Retrying setup.');
    }

    /**
     * Destroys an unprovisioned failed cloud VM and starts provisioning a clean replacement VM.
     */
    public function recreate(Server $server, ProviderManager $providers, ProvisioningPipeline $pipeline, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('manage', $server);

        if ($server->mode === ServerMode::Byo) {
            throw ValidationException::withMessages(['server' => 'Bring-your-own servers cannot be recreated automatically.']);
        }

        if ($server->status !== ServerStatus::Failed || $server->provisioned_at !== null) {
            throw ValidationException::withMessages(['server' => 'Only an unprovisioned failed server can be recreated.']);
        }

        // A monthly contract (Contabo) can't be deleted, only cancelled: recreating would pay for a second server.
        if ($server->provider_type?->billsMonthly() && $server->provider_server_id !== null) {
            throw ValidationException::withMessages(['server' => "{$server->provider_type->label()} servers are monthly contracts, so Upentra won't order a replacement. Retry provisioning instead, or reinstall the server in {$server->provider_type->label()}'s control panel."]);
        }

        if ($server->provider_server_id !== null && $server->providerAccount !== null) {
            try {
                $providers->for($server->providerAccount)->deleteServer($server->provider_server_id);
            } catch (ProviderServerNotFound) {
                // Already gone at the provider.
            } catch (Throwable $e) {
                throw ValidationException::withMessages(['server' => "Could not remove old VM at provider: {$e->getMessage()}"]);
            }
        }

        $server->tasks()->delete();
        $server->forceFill([
            'status' => ServerStatus::Pending,
            'provider_server_id' => null,
            'ipv4' => null,
            'ipv6' => null,
            'host_key_fingerprint' => null,
            'failed_step' => null,
            'failure_reason' => null,
        ])->save();

        $pipeline->start($server);
        $audit->record('server.recreated', $server);

        return $this->done("Recreating {$server->name} with a fresh VM.");
    }

    public function restartService(Server $server, string $service, SshService $ssh, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('operate', $server);

        $unit = self::SERVICES[$service] ?? null;
        if ($unit === null) {
            abort(404);
        }

        try {
            $result = $ssh->restartService($server, $unit);
            if ($result->exitCode !== 0) {
                throw ValidationException::withMessages(['server' => "Failed to restart {$unit}: ".trim($result->output)]);
            }
        } catch (SshException $e) {
            throw ValidationException::withMessages(['server' => $e->getMessage()]);
        }

        $audit->record('server.service_restarted', $server, ['service' => $unit]);

        return $this->done("Restarted {$unit}.");
    }

    public function logs(Request $request, Server $server, SshService $ssh): JsonResponse
    {
        Gate::authorize('view', $server);

        $data = $request->validate([
            'file' => ['required', Rule::in(array_keys(self::LOG_PATHS))],
            'lines' => ['nullable', 'integer', 'min:20', 'max:500'],
        ]);

        $path = self::LOG_PATHS[$data['file']];
        $lines = (int) ($data['lines'] ?? 150);

        try {
            $content = $ssh->readLog($server, $path, $lines);
        } catch (SshException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json(['file' => $data['file'], 'path' => $path, 'content' => $content]);
    }

    public function console(Request $request, Server $server, SshService $ssh, AuditLogger $audit): JsonResponse
    {
        Gate::authorize('manage', $server);

        $data = $request->validate([
            'command' => ['required', 'string', 'max:500'],
        ]);

        $cmd = trim($data['command']);

        try {
            $result = $ssh->execute($server, $cmd.' 2>&1', timeout: 30);
        } catch (SshException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        $audit->record('server.console_command', $server, ['command' => $cmd]);

        return response()->json([
            'output' => $result->output,
            'exitCode' => $result->exitCode,
            'timedOut' => $result->timedOut,
        ]);
    }

    public function storeSnapshot(Request $request, Server $server, ProviderManager $providers, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('manage', $server);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
        ]);

        $name = trim($data['name']);

        if ($server->mode !== ServerMode::Byo && $server->provider_server_id !== null && $server->providerAccount !== null) {
            try {
                $providers->for($server->providerAccount)->snapshot($server->provider_server_id, $name);
            } catch (Throwable $e) {
                throw ValidationException::withMessages(['snapshot' => "Could not create snapshot: {$e->getMessage()}"]);
            }
        }

        $snapshot = ServerSnapshot::query()->create([
            'team_id' => $server->team_id,
            'server_id' => $server->id,
            'name' => $name,
            'status' => 'completed',
        ]);

        $audit->record('server.snapshot_created', $server, ['snapshot' => $name]);

        return $this->done("Snapshot {$snapshot->name} initiated.");
    }

    public function destroySnapshot(Server $server, ServerSnapshot $snapshot, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('manage', $server);
        abort_unless($snapshot->server_id === $server->id, 404);

        $name = $snapshot->name;
        $snapshot->delete();
        $audit->record('server.snapshot_deleted', $server, ['snapshot' => $name]);

        return $this->done("Snapshot {$name} removed.");
    }

    public function updateAgent(Request $request, Server $server, UpdateAgent $update): RedirectResponse
    {
        Gate::authorize('manage', $server);
        $update->handle($server, $request->user());

        return $this->done('Metrics agent updated.');
    }

    public function refreshPhpInventory(Server $server, PhpVersionManager $php): JsonResponse
    {
        Gate::authorize('manage', $server);
        $inventory = $php->inventory($server);

        return response()->json([
            'phpInventory' => $inventory,
            'phpInventoryAt' => $server->fresh()?->php_inventory_at?->toIso8601String(),
        ]);
    }

    public function installPhpVersion(Request $request, Server $server, PhpVersionManager $php): RedirectResponse
    {
        Gate::authorize('manage', $server);

        $data = $request->validate([
            'version' => ['required', 'string', Rule::in(PhpVersionManager::SUPPORTED)],
        ]);

        $php->install($server, $data['version'], $request->user());

        return $this->done("Installed PHP {$data['version']} and started php{$data['version']}-fpm on {$server->name}.");
    }

    public function destroy(Request $request, Server $server, DeleteServer $deleteServer): RedirectResponse
    {
        Gate::authorize('manage', $server);

        // Typed confirmation, checked here too so a bare DELETE can't skip the dialog.
        // TrimStrings has already removed surrounding spaces; the match is case-sensitive.
        $typed = $request->input('confirm_name');
        if (! is_string($typed) || $typed !== $server->name) {
            throw ValidationException::withMessages(['confirm_name' => "Type {$server->name} to confirm."]);
        }

        $deleteServer->handle($server);

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$server->name} is being removed."]);

        return to_route('servers.index');
    }

    public function updateTags(Request $request, Server $server, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('manage', $server);

        $data = $request->validate([
            'tags' => ['required', 'array', 'max:12'],
            'tags.*' => ['string', 'max:32', 'regex:/^[A-Za-z0-9._-]+$/'],
        ]);

        $tags = array_values(array_unique(array_map('trim', $data['tags'])));
        $server->forceFill(['tags' => $tags])->save();
        $audit->record('server.tags_updated', $server, ['tags' => $tags]);

        return $this->done("Tags updated for {$server->name}.");
    }

    /** The port Upentra connects to over SSH, for a server whose SSH moved off the one it was added with. */
    public function updateSshPort(Request $request, Server $server, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('manage', $server);

        $data = $request->validate([
            'ssh_port' => ['required', 'integer', 'between:1,65535'],
        ]);

        $old = $server->ssh_port;
        $port = (int) $data['ssh_port'];
        $server->forceFill(['ssh_port' => $port])->save();
        // A server marked down because the old port didn't answer gets checked again right away.
        Cache::forget(ProbeServer::failuresKey($server->id));
        Cache::forget(ProbeServer::nextAttemptKey($server->id));
        Cache::forget(CheckSshPort::failuresKey($server->id));
        CheckSshPort::dispatch($server->id);
        $audit->record('server.ssh_port_updated', $server, ['from' => $old, 'to' => $port]);

        return $this->done("{$server->name} now uses SSH port {$port}.");
    }

    /** Works out why SSH fails (down, blocked, port moved) and switches to a moved port it can prove is this server. */
    public function checkConnection(Server $server, ConnectionDoctor $doctor, AuditLogger $audit): JsonResponse
    {
        Gate::authorize('manage', $server);
        abort_if($server->ipv4 === null, 422, 'This server has no address yet.');

        $old = $server->ssh_port;
        $report = $doctor->diagnose($server);

        if ($report['repaired']) {
            $audit->record('server.ssh_port_repaired', $server, ['from' => $old, 'to' => $report['port']]);
        }

        return response()->json($report);
    }

    public function moveProject(Request $request, Server $server, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('manage', $server);

        $data = $request->validate([
            'project' => ['required', 'string', 'size:26'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $target = $user->teams()->where('teams.ulid', $data['project'])->first();

        if ($target === null) {
            throw ValidationException::withMessages(['project' => 'Choose a project you belong to.']);
        }

        $targetRole = $user->roleOn($target);
        if ($targetRole === null || ! $targetRole->can(Permission::ManageServers)) {
            abort(403, 'You must be an Owner or Admin on the target project to move a server into it.');
        }

        $server->forceFill(['team_id' => $target->id])->save();
        $audit->record('server.moved_project', $server, ['target_team' => $target->ulid]);

        return $this->done("{$server->name} moved to {$target->name}.");
    }

    public function bulkAction(Request $request, ServerPower $power, DeleteServer $deleteServer, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'action' => ['required', 'string', Rule::in(['reboot', 'power-off', 'tag', 'delete'])],
            'servers' => ['required', 'array', 'min:1', 'max:50'],
            'servers.*' => ['string', 'size:26'],
            'tag' => ['nullable', 'string', 'max:32', 'regex:/^[A-Za-z0-9._-]+$/'],
        ]);

        if ($data['action'] === 'delete') {
            $selected = count(array_unique($data['servers']));
            $phrase = "delete {$selected} ".($selected === 1 ? 'server' : 'servers');
            if ($request->input('confirm_text') !== $phrase) {
                throw ValidationException::withMessages(['confirm_text' => "Type {$phrase} to confirm."]);
            }
        }

        $targets = Server::query()->whereIn('ulid', $data['servers'])->get();
        $count = 0;

        foreach ($targets as $server) {
            if (! Gate::allows('manage', $server)) {
                continue;
            }

            if ($data['action'] === 'reboot' && $server->status === ServerStatus::Ready) {
                $power->reboot($server);
                $count++;
            } elseif ($data['action'] === 'power-off' && $server->status === ServerStatus::Ready && $server->mode->value !== 'byo') {
                $power->powerOff($server);
                $count++;
            } elseif ($data['action'] === 'tag' && ! empty($data['tag'])) {
                $tags = array_values(array_unique([...($server->tags ?? []), trim((string) $data['tag'])]));
                $server->forceFill(['tags' => $tags])->save();
                $audit->record('server.tags_updated', $server, ['tags' => $tags]);
                $count++;
            } elseif ($data['action'] === 'delete' && $server->status !== ServerStatus::Deleting) {
                $deleteServer->handle($server);
                $count++;
            }
        }

        return $this->done("Applied {$data['action']} to {$count} ".($count === 1 ? 'server' : 'servers').'.');
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
