<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teams;

use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Jobs\SyncProviderCatalog;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Providers\Models\ProviderRegion;
use App\Domains\Providers\ProviderManager;
use App\Domains\Providers\Repositories\ProviderAccountRepository;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use App\Http\Controllers\Controller;
use App\Http\Requests\Providers\StoreProviderAccountRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class ProviderAccountController extends Controller
{
    public function __construct(private readonly ProviderAccountRepository $accounts) {}

    public function index(Team $team): Response
    {
        Gate::authorize('view', $team);

        return Inertia::render('teams/providers', [
            'team' => ['ulid' => $team->ulid, 'name' => $team->name],
            'accounts' => self::present($this->accounts->forTeam($team)->all()),
            'types' => self::types(),
            'can' => ['manage' => Gate::allows('manageProviders', $team)],
        ]);
    }

    public function store(StoreProviderAccountRequest $request, Team $team, ProviderManager $providers): RedirectResponse
    {
        Gate::authorize('manageProviders', $team);

        $account = $this->accounts->createForTeam(
            $team,
            $request->providerType(),
            $request->string('name')->trim()->toString(),
            $request->credentials(),
        );

        if (ProviderRegion::query()->where('provider_type', $account->type)->where('available', true)->doesntExist()) {
            try {
                (new SyncProviderCatalog($account->type))->handle($providers);
            } catch (Throwable) {
                SyncProviderCatalog::dispatch($account->type);
            }
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$account->name} connected."]);

        return back();
    }

    public function destroy(Team $team, string $account): RedirectResponse
    {
        Gate::authorize('manageProviders', $team);

        $model = $this->accounts->findForTeam($team, $account) ?? abort(404);
        $this->accounts->delete($model);

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$model->name} removed."]);

        return back();
    }

    /**
     * @param  array<int, ProviderAccount>  $accounts
     * @return list<array<string, mixed>>
     */
    public static function present(array $accounts): array
    {
        return array_map(fn (ProviderAccount $a): array => [
            'ulid' => $a->ulid,
            'name' => $a->name,
            'type' => $a->type->value,
            'typeLabel' => $a->type->label(),
            'lastValidatedAt' => $a->last_validated_at?->toIso8601String(),
            'servers' => Server::withoutTeamScope()->where('provider_account_id', $a->id)->count(),
        ], array_values($accounts));
    }

    /**
     * @return list<array{value: string, label: string, fields: list<array{key: string, label: string, secret: bool}>, monthly: bool}>
     */
    public static function types(): array
    {
        return array_map(fn (ProviderType $t) => [
            'value' => $t->value,
            'label' => $t->label(),
            'fields' => $t->credentialFields(),
            'monthly' => $t->billsMonthly(),
        ], ProviderType::available());
    }
}
