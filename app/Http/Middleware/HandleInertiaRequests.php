<?php

namespace App\Http\Middleware;

use App\Domains\Billing\Services\Trials;
use App\Domains\Platform\Services\BrandTheme;
use App\Domains\Platform\Services\Logo;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'logoUrl' => fn () => app(Logo::class)->url(),
            'brandTheme' => fn () => $this->brandTheme($request),
            'auth' => [
                'user' => $request->user(),
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            ...$this->teamProps($request),
            'serverModes' => fn () => $request->user() !== null ? app(PlatformSettings::class)->serverModes() : null,
            'isSuperAdmin' => $request->user() instanceof User && $request->user()->is_super_admin,
        ];
    }

    /**
     * The colours this user sees, and their stylesheet (empty for the built-in Teal look).
     *
     * @return array{preset: string, sidebar: string, primary: string, css: string}
     */
    private function brandTheme(Request $request): array
    {
        $user = $request->user();
        $theme = app(BrandTheme::class)->effective($user instanceof User ? $user : null);

        return [...$theme, 'css' => BrandTheme::css($theme)];
    }

    /**
     * @return array{currentTeam: array{ulid: string, name: string, role: string|null}|null, teams: list<array{ulid: string, name: string}>, trialBanner: mixed}
     */
    private function teamProps(Request $request): array
    {
        $user = $request->user();
        $team = app(CurrentTeam::class)->get();

        if (! $user instanceof User || $team === null) {
            return ['currentTeam' => null, 'teams' => [], 'trialBanner' => null, 'hasDocker' => false];
        }

        return [
            'currentTeam' => [
                'ulid' => $team->ulid,
                'name' => $team->name,
                'role' => $user->roleOn($team)?->value,
            ],
            'teams' => array_values($user->teams()->orderBy('teams.id')->get()
                ->map(fn (Team $t): array => ['ulid' => $t->ulid, 'name' => $t->name])
                ->all()),
            // A running free trial of the current team, for the banner above every page.
            'trialBanner' => fn () => ($trial = Trials::status($team)) === null ? null : $trial + ['billingUrl' => route('teams.billing.show', $team)],
            // The sidebar shows Docker once a server of the team has Docker Engine.
            'hasDocker' => fn () => Server::withoutTeamScope()->where('team_id', $team->id)->whereNotNull('docker_installed_at')->exists(),
        ];
    }
}
