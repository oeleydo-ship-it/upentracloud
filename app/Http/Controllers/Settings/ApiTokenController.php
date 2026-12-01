<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Domains\Audit\Services\SecurityEventRecorder;
use App\Domains\Billing\Services\PlanLimitGuard;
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
use Laravel\Sanctum\NewAccessToken;

class ApiTokenController extends Controller
{
    /** Abilities a token may carry; intersected with the user's team role at request time (phase 5 API). */
    public const ABILITIES = ['read', 'write', 'deploy'];

    /** Lifetimes offered when creating a token; null (sent as an empty value) means it never expires. */
    public const EXPIRY_DAYS = [30, 90, 365];

    private const DEFAULT_EXPIRY_DAYS = 90;

    public function index(Request $request, CurrentTeam $currentTeam, PlanLimitGuard $limits): Response
    {
        $team = $currentTeam->get();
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
                'expiresAt' => $token->expires_at?->toIso8601String(),
                'createdAt' => $token->created_at?->toIso8601String(),
            ])->values()->all(),
            'availableAbilities' => self::ABILITIES,
            'expiryOptions' => self::EXPIRY_DAYS,
            'defaultExpiryDays' => self::DEFAULT_EXPIRY_DAYS,
            'tokenTeam' => $team?->name,
            // New tokens need the plan's API access and a free token slot in the current team.
            'apiAccess' => $team !== null && $limits->features($team)['apiAccess'],
            'apiUpgradeMessage' => PlanLimitGuard::featureMessage('api_access'),
            'quota' => $team !== null ? $limits->quota($team, 'api_tokens') : null,
        ]);
    }

    public function store(Request $request, SecurityEventRecorder $security, CurrentTeam $currentTeam, PlanLimitGuard $limits): RedirectResponse
    {
        $team = $currentTeam->get();
        abort_if($team === null, 403);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => ['string', Rule::in(self::ABILITIES)],
            'expires_in_days' => ['nullable', 'integer', Rule::in(self::EXPIRY_DAYS)],
        ]);
        $limits->ensureFeature($team, 'api_access');

        // Left out entirely (an older client): the safe default. Sent empty: never expires.
        $days = $request->exists('expires_in_days')
            ? ($validated['expires_in_days'] ?? null)
            : self::DEFAULT_EXPIRY_DAYS;
        $expiresAt = $days === null ? null : now()->addDays((int) $days);

        /** @var User $user */
        $user = $request->user();
        /** @var list<string> $abilities */
        $abilities = array_values(array_unique($validated['abilities']));

        $newToken = $limits->within($team, 'api_tokens', function () use ($team, $user, $validated, $abilities, $expiresAt): NewAccessToken {
            $newToken = $user->createToken($validated['name'], $abilities, $expiresAt);
            $newToken->accessToken->forceFill(['team_id' => $team->id])->save();

            return $newToken;
        });

        $security->record('api_token.created', $user, [
            'name' => $validated['name'],
            'abilities' => $abilities,
            'team_ulid' => $team->ulid,
            'expires_at' => $expiresAt?->toIso8601String(),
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
