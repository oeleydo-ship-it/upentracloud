<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Http\Controllers\Controller;
use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Who the calling token acts as. An explicit allowlist: never serialize the User model here. */
class MeController extends Controller
{
    public function __invoke(Request $request, CurrentTeam $currentTeam): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $token = $user->currentAccessToken();
        $team = $currentTeam->get();

        return response()->json(['data' => [
            'name' => $user->name,
            'email' => $user->email,
            'team' => $team === null ? null : ['ulid' => $team->ulid, 'name' => $team->name],
            'abilities' => $token instanceof PersonalAccessToken ? array_values($token->abilities ?? []) : [],
            'tokenExpiresAt' => $token instanceof PersonalAccessToken ? $token->expires_at?->toIso8601String() : null,
        ]]);
    }
}
