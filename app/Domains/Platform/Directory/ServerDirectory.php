<?php

declare(strict_types=1);

namespace App\Domains\Platform\Directory;

use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;

/** Servers of every team, for the super admin. Deleted ones only when filtered for. */
final class ServerDirectory
{
    /** @return array{data: list<array<string, mixed>>, meta: array{page: int, lastPage: int, total: int}} */
    public function list(?string $q, ?ServerStatus $status, ?ServerMode $mode): array
    {
        $query = Server::withoutTeamScope()->with('team.owner')->latest('created_at')->latest('id');

        if ($status === ServerStatus::Deleted) {
            $query->withTrashed()->where(fn ($w) => $w->where('status', ServerStatus::Deleted)->orWhereNotNull('deleted_at'));
        } elseif ($status !== null) {
            $query->where('status', $status);
        }

        if ($mode !== null) {
            $query->where('mode', $mode);
        }

        if ($q !== null) {
            $query->where(fn ($w) => $w->where('name', 'like', Page::like($q))
                ->orWhere('ipv4', 'like', Page::like($q))
                ->orWhereIn('team_id', Team::query()->where('name', 'like', Page::like($q))->select('id')));
        }

        return Page::paginate($query, fn (Server $server): array => [
            'ulid' => $server->ulid,
            'name' => $server->name,
            'team' => ['ulid' => $server->team?->ulid, 'name' => $server->team?->name],
            'owner' => $server->team?->owner?->email,
            'mode' => $server->mode->value,
            'modeLabel' => $server->mode->label(),
            'provider' => $server->provider_type?->label(),
            'region' => $server->region,
            'size' => $server->size,
            'ip' => $server->ipv4,
            'status' => $server->trashed() ? ServerStatus::Deleted->value : $server->status->value,
            'statusLabel' => $server->trashed() ? ServerStatus::Deleted->label() : $server->status->label(),
            'monthlyPrice' => $server->monthly_cap,
            'createdAt' => $server->created_at?->toIso8601String(),
        ]);
    }

    /** @return list<array{value: string, label: string}> */
    public static function statuses(): array
    {
        return array_map(fn (ServerStatus $s): array => ['value' => $s->value, 'label' => $s->label()], ServerStatus::cases());
    }

    /** @return list<array{value: string, label: string}> */
    public static function modes(): array
    {
        return array_map(fn (ServerMode $m): array => ['value' => $m->value, 'label' => $m->label()], ServerMode::cases());
    }
}
