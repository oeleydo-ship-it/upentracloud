<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teams;

use App\Domains\Billing\Services\CostAnalytics;
use App\Domains\Providers\Drivers\DigitalOceanProvider;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Providers\ProviderManager;
use App\Domains\Teams\Enums\Permission;
use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/** Cost analytics for the current project: owners (billing) and admins (servers) only. */
class CostController extends Controller
{
    public const BALANCE_TTL = 3600;

    public function index(Request $request, CostAnalytics $costs, ProviderManager $providers): Response
    {
        /** @var User $user */
        $user = $request->user();
        $team = app(CurrentTeam::class)->get() ?? abort(404);
        abort_unless(
            $user->hasPermission($team, Permission::ManageBilling) || $user->hasPermission($team, Permission::ManageServers),
            403,
        );

        $periods = CostAnalytics::periods();
        $period = (string) ($request->validate(['month' => ['nullable', Rule::in($periods)]])['month'] ?? $periods[0]);

        return Inertia::render('costs/index', [
            'month' => $costs->month($team, $period),
            'history' => $costs->history($team),
            'periods' => $periods,
            // ProviderAccount has no team scope: filter by team explicitly (platform accounts have no team).
            'digitalOcean' => ProviderAccount::query()->where('team_id', $team->id)->where('type', ProviderType::DigitalOcean)->orderBy('name')->get()
                ->map(fn (ProviderAccount $account) => [
                    'name' => $account->name,
                    'balance' => Cache::remember("cost:do-balance:{$account->id}", self::BALANCE_TTL, function () use ($providers, $account) {
                        try {
                            $driver = $providers->for($account);

                            return $driver instanceof DigitalOceanProvider ? $driver->balance() : null;
                        } catch (Throwable $e) {
                            report($e);

                            return null;
                        }
                    }),
                ])->values()->all(),
            'teamUlid' => $team->ulid,
        ]);
    }
}
