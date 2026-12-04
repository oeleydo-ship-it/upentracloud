<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * When the current team requires two-factor authentication, members without 2FA or a passkey
 * can't use the team's pages or API until they set one up. Their own account settings, the
 * 2FA and passkey setup routes, signing out and switching to another team stay open.
 */
class RequireTeamTwoFactor
{
    public const string MESSAGE = 'This team requires two-factor authentication or a passkey. Set one up below to continue.';

    /** Paths a member must still reach to fix it, or that aren't about the team. */
    private const array OPEN = [
        'settings', 'settings/*', 'user/*', 'passkeys/*', 'two-factor-challenge', 'logout',
        'current-team', 'teams', 'teams/create', 'email/*', 'invitations/*', 'broadcasting/*',
        'admin', 'admin/*', 'webhooks/*', 'byo/*', 'api/agent/*', 'install', 'install/*',
    ];

    public function __construct(private readonly CurrentTeam $currentTeam) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User || $request->is(...self::OPEN)) {
            return $next($request);
        }

        $team = $this->currentTeam->get();
        if ($team === null || ! $team->require_two_factor || $user->hasSecondFactor()) {
            return $next($request);
        }

        if ($request->expectsJson() || $request->is('api/*')) {
            abort(403, self::MESSAGE);
        }

        Inertia::flash('toast', ['type' => 'warning', 'message' => self::MESSAGE]);

        return redirect()->route('security.edit');
    }
}
