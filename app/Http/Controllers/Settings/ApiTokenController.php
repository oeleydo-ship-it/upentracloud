<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Domains\Audit\Services\SecurityEventRecorder;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Http\Controllers\Controller;
use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ApiTokenController extends Controller
{
    /** Abilities a token may carry; intersected with the user's team role at request time (phase 5 API). */
    public const ABILITIES = ['read', 'write', 'deploy'];

    public function index(Request $request, CurrentTeam $currentTeam): Response
    {
        /** @var User $user */
        $user = $request->user();

        $tokens = PersonalAccessToken::query()->whereMorphedTo('tokenable', $user)->latest()->get();
        $teamNames = Team::query()->whereIn('id', $tokens->pluck('team_id')->filter())->pluck('name', 'id');

        return Inertia::render('settings/api-tokens', [
            'tokens' => $tokens->map(fn (PersonalAccessToken $token): array => [
                'id' => $token->id,
                'name' => $token->name,
                'team' => $teamNames[$token->team_id] ?? null,
                'abilities' => $token->abilities,
                'lastUsedAt' => $token->last_used_at?->toIso8601String(),
                'createdAt' => $token->created_at?->toIso8601String(),
            ])->values()->all(),
            'availableAbilities' => self::ABILITIES,
            'currentTeam' => $currentTeam->get()?->name,
        ]);
    }

    public function store(Request $request, SecurityEventRecorder $security, CurrentTeam $currentTeam): RedirectResponse
    {
        $team = $currentTeam->get();
        abort_if($team === null, 403);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => ['string', Rule::in(self::ABILITIES)],
        ]);

        /** @var User $user */
        $user = $request->user();
        /** @var list<string> $abilities */
        $abilities = array_values(array_unique($validated['abilities']));

        $newToken = $user->createToken($validated['name'], $abilities);
        $newToken->accessToken->forceFill(['team_id' => $team->id])->save();

        $security->record('api_token.created', $user, [
            'name' => $validated['name'],
            'abilities' => $abilities,
            'team_ulid' => $team->ulid,
        ]);

        Inertia::flash('plainToken', $newToken->plainTextToken);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Token created. Copy it now; you won\'t see it again.']);

        return to_route('api-tokens.index');
    }

    public function destroy(Request $request, int $token, SecurityEventRecorder $security): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        // Scoped to the user's own tokens: another user's id is a 404.
        $model = $user->tokens()->whereKey($token)->firstOrFail();
        $model->delete();

        $security->record('api_token.revoked', $user, ['name' => $model->name]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Token revoked.']);

        return to_route('api-tokens.index');
    }
}
