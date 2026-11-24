<?php

declare(strict_types=1);

namespace App\Domains\Platform\Directory;

use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Tenancy\TeamScope;

/** Deployments of every team, newest first, for the super admin. */
final class DeploymentDirectory
{
    /** @return array{data: list<array<string, mixed>>, meta: array{page: int, lastPage: int, total: int}} */
    public function list(?string $q, ?DeploymentStatus $status): array
    {
        // Eager loads pass through the fail-closed team scope too, so each one leaves it.
        $query = Deployment::withoutTeamScope()
            ->with([
                'team',
                'application' => fn ($a) => $a->withoutGlobalScope(TeamScope::class)->withTrashed(),
                'application.server' => fn ($s) => $s->withoutGlobalScope(TeamScope::class)->withTrashed(),
            ])
            ->latest('created_at')->latest('id');

        if ($status !== null) {
            $query->where('status', $status);
        }

        if ($q !== null) {
            $query->where(fn ($w) => $w
                ->whereIn('application_id', Application::withoutTeamScope()->withTrashed()->where('name', 'like', Page::like($q))->select('id'))
                ->orWhereIn('team_id', Team::query()->where('name', 'like', Page::like($q))->select('id')));
        }

        return Page::paginate($query, function (Deployment $deployment): array {
            $application = $deployment->getRelationValue('application');
            $application = $application instanceof Application ? $application : null;
            $server = $application?->getRelationValue('server');

            return [
                'ulid' => $deployment->ulid,
                'application' => $application?->name,
                'server' => $server instanceof Server ? $server->name : null,
                'team' => $deployment->team?->name,
                'status' => $deployment->status->value,
                'statusLabel' => $deployment->status->label(),
                'trigger' => $deployment->trigger,
                'branch' => $deployment->branch,
                'commit' => $deployment->commit_sha !== null ? substr($deployment->commit_sha, 0, 7) : null,
                'failureReason' => $deployment->failure_reason,
                'duration' => $deployment->started_at !== null && $deployment->finished_at !== null
                    ? (int) $deployment->started_at->diffInSeconds($deployment->finished_at) : null,
                'createdAt' => $deployment->created_at?->toIso8601String(),
            ];
        });
    }

    /** @return list<array{value: string, label: string}> */
    public static function statuses(): array
    {
        return array_map(fn (DeploymentStatus $s): array => ['value' => $s->value, 'label' => $s->label()], DeploymentStatus::cases());
    }
}
