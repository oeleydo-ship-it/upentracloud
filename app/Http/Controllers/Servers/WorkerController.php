<?php

declare(strict_types=1);

namespace App\Http\Controllers\Servers;

use App\Domains\Scheduling\Actions\ControlWorker;
use App\Domains\Scheduling\Actions\DeleteWorker;
use App\Domains\Scheduling\Actions\SaveWorker;
use App\Domains\Scheduling\Actions\SyncWorkers;
use App\Domains\Scheduling\Models\Worker;
use App\Domains\Scheduling\Services\WorkerStatus;
use App\Domains\Servers\Models\Server;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class WorkerController extends Controller
{
    public function store(Request $request, Server $server, SaveWorker $save): RedirectResponse
    {
        Gate::authorize('manage', $server);
        [, $synced] = $save->handle($server, $this->input($request), by: $request->user());

        return $this->done($synced, 'Worker added.');
    }

    public function update(Request $request, Server $server, Worker $worker, SaveWorker $save): RedirectResponse
    {
        Gate::authorize('manage', $server);
        [, $synced] = $save->handle($server, $this->input($request), $worker, $request->user());

        return $this->done($synced, 'Worker saved.');
    }

    public function destroy(Request $request, Server $server, Worker $worker, DeleteWorker $delete): RedirectResponse
    {
        Gate::authorize('manage', $server);

        return $this->done($delete->handle($worker, $request->user()), 'Worker deleted.');
    }

    public function control(Request $request, Server $server, Worker $worker, string $action, ControlWorker $control): RedirectResponse
    {
        Gate::authorize('operate', $server);
        $control->handle($worker, $action, $request->user());

        return $this->done(true, match ($action) {
            'start' => 'Worker started.',
            'stop' => 'Worker stopped.',
            default => 'Worker restarted.',
        });
    }

    public function status(Server $server, WorkerStatus $status): JsonResponse
    {
        Gate::authorize('view', $server);

        return response()->json((object) $status->for($server));
    }

    public function sync(Request $request, Server $server, SyncWorkers $sync): RedirectResponse
    {
        Gate::authorize('manage', $server);

        return $this->done($sync->handle($server, $request->user()), 'Workers updated.');
    }

    /**
     * @return array{command?: string|null, processes: int, application?: string|null, queue_for?: string|null}
     */
    private function input(Request $request): array
    {
        $data = $request->validate([
            'queue_for' => ['nullable', 'string', 'max:26'],
            'application' => ['nullable', 'string', 'max:26'],
            'command' => ['nullable', 'string', 'max:2000'],
            'processes' => ['required', 'integer', 'between:1,10'],
        ]);

        return [
            'queue_for' => $data['queue_for'] ?? null,
            'application' => $data['application'] ?? null,
            'command' => $data['command'] ?? null,
            'processes' => (int) $data['processes'],
        ];
    }

    private function done(bool $synced, string $message): RedirectResponse
    {
        Inertia::flash('toast', $synced
            ? ['type' => 'success', 'message' => $message]
            : ['type' => 'warning', 'message' => "Saved, but the server couldn't be updated. Retry from the Workers tab."]);

        return back();
    }
}
