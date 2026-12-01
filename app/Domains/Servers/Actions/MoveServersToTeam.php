<?php

declare(strict_types=1);

namespace App\Domains\Servers\Actions;

use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Backups\Models\Backup;
use App\Domains\Backups\Models\BackupSchedule;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Databases\Models\DatabaseUser;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Domains\Models\Domain;
use App\Domains\Scheduling\Models\CronJob;
use App\Domains\Scheduling\Models\Worker;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerSnapshot;
use App\Domains\Teams\Models\Team;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Moves servers, and everything that lives on them, from one team to another in one
 * transaction. The caller has checked that the user owns both teams; each server is
 * still authorized with the "manage" ability.
 */
final class MoveServersToTeam
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @param  Collection<int, Server>  $servers */
    public function handle(Collection $servers, Team $from, Team $to): void
    {
        DB::transaction(function () use ($servers, $from, $to): void {
            foreach ($servers as $server) {
                Gate::authorize('manage', $server);
                $appIds = Application::withoutTeamScope()->where('server_id', $server->id)->pluck('id')->all();

                if ($appIds !== []) {
                    Domain::withoutTeamScope()->whereIn('application_id', $appIds)->update(['team_id' => $to->id]);
                    Deployment::withoutTeamScope()->whereIn('application_id', $appIds)->update(['team_id' => $to->id]);
                    Application::withoutTeamScope()->whereIn('id', $appIds)->update(['team_id' => $to->id]);
                }

                DatabaseInstance::withoutTeamScope()->where('server_id', $server->id)->update(['team_id' => $to->id]);
                DatabaseUser::withoutTeamScope()->where('server_id', $server->id)->update(['team_id' => $to->id]);
                CronJob::withoutTeamScope()->where('server_id', $server->id)->update(['team_id' => $to->id]);
                Worker::withoutTeamScope()->where('server_id', $server->id)->update(['team_id' => $to->id]);
                BackupSchedule::withoutTeamScope()->where('server_id', $server->id)->update(['team_id' => $to->id]);
                Backup::withoutTeamScope()->where('server_id', $server->id)->update(['team_id' => $to->id]);
                ServerSnapshot::withoutTeamScope()->where('server_id', $server->id)->update(['team_id' => $to->id]);

                $server->forceFill(['team_id' => $to->id])->saveQuietly();
                $this->audit->record('server.moved_to_team', $server, ['to_team' => $to->name], $from);
            }
        });
    }
}
