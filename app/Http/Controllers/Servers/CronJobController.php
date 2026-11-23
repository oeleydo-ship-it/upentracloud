<?php

declare(strict_types=1);

namespace App\Http\Controllers\Servers;

use App\Domains\Scheduling\Actions\DeleteCronJob;
use App\Domains\Scheduling\Actions\SaveCronJob;
use App\Domains\Scheduling\Actions\SyncCrontab;
use App\Domains\Scheduling\Models\CronJob;
use App\Domains\Servers\Models\Server;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class CronJobController extends Controller
{
    public function store(Request $request, Server $server, SaveCronJob $save): RedirectResponse
    {
        Gate::authorize('manage', $server);
        [$job, $synced] = $save->handle($server, $this->input($request), by: $request->user());

        return $this->done($synced, 'Cron job added.');
    }

    public function update(Request $request, Server $server, CronJob $cronJob, SaveCronJob $save): RedirectResponse
    {
        Gate::authorize('manage', $server);
        [$job, $synced] = $save->handle($server, $this->input($request), $cronJob, $request->user());

        return $this->done($synced, 'Cron job saved.');
    }

    public function destroy(Request $request, Server $server, CronJob $cronJob, DeleteCronJob $delete): RedirectResponse
    {
        Gate::authorize('manage', $server);

        return $this->done($delete->handle($cronJob, $request->user()), 'Cron job deleted.');
    }

    public function sync(Request $request, Server $server, SyncCrontab $sync): RedirectResponse
    {
        Gate::authorize('manage', $server);

        return $this->done($sync->handle($server, $request->user()), 'Crontab updated.');
    }

    /**
     * @return array{expression?: string|null, command?: string|null, description?: string|null, scheduler_for?: string|null}
     */
    private function input(Request $request): array
    {
        /** @var array{expression?: string|null, command?: string|null, description?: string|null, scheduler_for?: string|null} */
        return $request->validate([
            'scheduler_for' => ['nullable', 'string', 'max:26'],
            'expression' => ['nullable', 'string', 'max:100'],
            'command' => ['nullable', 'string', 'max:2000'],
            'description' => ['nullable', 'string', 'max:200'],
        ]);
    }

    private function done(bool $synced, string $message): RedirectResponse
    {
        Inertia::flash('toast', $synced
            ? ['type' => 'success', 'message' => $message]
            : ['type' => 'warning', 'message' => "Saved, but the server couldn't be updated. Retry from the Cron tab."]);

        return back();
    }
}
