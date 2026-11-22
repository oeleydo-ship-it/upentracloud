<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teams;

use App\Domains\Teams\Actions\SwitchTeam;
use App\Domains\Teams\Models\Team;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class CurrentTeamController extends Controller
{
    public function update(Request $request, SwitchTeam $switchTeam): RedirectResponse
    {
        $validated = $request->validate(['team' => ['required', 'string', 'size:26']]);

        /** @var User $user */
        $user = $request->user();
        $team = Team::query()->where('ulid', $validated['team'])->first();

        abort_if($team === null || ! $user->belongsToTeam($team), 403);

        $switchTeam->handle($user, $team);

        return to_route('dashboard');
    }
}
