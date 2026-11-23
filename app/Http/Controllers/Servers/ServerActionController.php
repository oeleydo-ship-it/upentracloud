<?php

declare(strict_types=1);

namespace App\Http\Controllers\Servers;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Monitoring\Actions\UpdateAgent;
use App\Domains\Provisioning\ProvisioningPipeline;
use App\Domains\Servers\Actions\DeleteServer;
use App\Domains\Servers\Actions\ServerPower;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class ServerActionController extends Controller
{
    public function reboot(Server $server, ServerPower $power): RedirectResponse
    {
        Gate::authorize('manage', $server);
        $power->reboot($server);

        return $this->done("{$server->name} is rebooting.");
    }

    public function powerOff(Server $server, ServerPower $power): RedirectResponse
    {
        Gate::authorize('manage', $server);
        $power->powerOff($server);

        return $this->done("{$server->name} is powered off.");
    }

    public function powerOn(Server $server, ServerPower $power): RedirectResponse
    {
        Gate::authorize('manage', $server);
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

    public function updateAgent(Request $request, Server $server, UpdateAgent $update): RedirectResponse
    {
        Gate::authorize('manage', $server);
        $update->handle($server, $request->user());

        return $this->done('Metrics agent updated.');
    }

    public function destroy(Server $server, DeleteServer $deleteServer): RedirectResponse
    {
        Gate::authorize('manage', $server);
        $deleteServer->handle($server);

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$server->name} is being removed."]);

        return to_route('servers.index');
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
