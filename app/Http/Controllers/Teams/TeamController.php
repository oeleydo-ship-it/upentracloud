<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teams;

use App\Domains\Teams\Actions\CreateTeam;
use App\Http\Controllers\Controller;
use App\Http\Requests\Teams\StoreTeamRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;

class TeamController extends Controller
{
    public function store(StoreTeamRequest $request, CreateTeam $createTeam): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $createTeam->handle($user, $request->string('name')->trim()->toString());

        return to_route('dashboard')->with('status', 'Team created.');
    }
}
