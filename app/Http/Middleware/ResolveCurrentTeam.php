<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domains\Teams\Actions\ResolveUserTeam;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Models\PersonalAccessToken;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveCurrentTeam
{
    public const INVALID_TOKEN_TEAM = 'This token is not valid for any of your teams.';

    public function __construct(
        private readonly ResolveUserTeam $resolveUserTeam,
        private readonly CurrentTeam $currentTeam,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return $next($request);
        }

        $token = $user->currentAccessToken();

        // A stored API token acts for the team it was created on, never the user's current
        // dashboard team. Session logins (and Sanctum's test doubles) resolve as before.
        if ($token instanceof PersonalAccessToken && $token->exists) {
            $team = $token->team_id === null ? null : Team::query()->find($token->team_id);

            if ($team === null || ! $user->belongsToTeam($team)) {
                return response()->json(['message' => self::INVALID_TOKEN_TEAM], 403);
            }

            $this->currentTeam->set($team);

            return $next($request);
        }

        $this->currentTeam->set($this->resolveUserTeam->handle($user));

        return $next($request);
    }
}
