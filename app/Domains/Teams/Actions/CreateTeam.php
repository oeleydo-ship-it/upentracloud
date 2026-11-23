<?php

declare(strict_types=1);

namespace App\Domains\Teams\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Notifications\Services\NotificationChannels;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class CreateTeam
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function handle(User $owner, string $name, bool $personal = false): Team
    {
        return DB::transaction(function () use ($owner, $name, $personal): Team {
            $team = Team::create([
                'name' => $name,
                'owner_id' => $owner->id,
                'personal_team' => $personal,
            ]);

            $team->members()->attach($owner->id, ['role' => TeamRole::Owner->value]);
            app(NotificationChannels::class)->ensureDefaults($team, $owner);

            $owner->forceFill(['current_team_id' => $team->id])->save();

            $this->audit->record('team.created', $team, ['name' => $name, 'personal' => $personal], $team);

            return $team;
        });
    }
}
