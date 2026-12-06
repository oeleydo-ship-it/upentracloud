<?php

declare(strict_types=1);

namespace App\Http\Controllers\Servers;

use App\Domains\Applications\Models\Application;
use App\Domains\Backups\Models\BackupSchedule;
use App\Domains\Billing\Models\ManagedServerPlan;
use App\Domains\Billing\Services\ManagedServerBilling;
use App\Domains\Billing\Services\PlanLimitGuard;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Jobs\SyncProviderCatalog;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Providers\Models\ProviderRegion;
use App\Domains\Providers\Models\ProviderSize;
use App\Domains\Providers\ProviderManager;
use App\Domains\Providers\Repositories\ProviderAccountRepository;
use App\Domains\Scheduling\Services\CronSchedule;
use App\Domains\Servers\Actions\ByoConnection;
use App\Domains\Servers\Actions\CreateServer;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerSnapshot;
use App\Domains\Servers\Presenters\OperatePresenter;
use App\Domains\Servers\Presenters\ServerPresenter;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Http\Controllers\Controller;
use App\Http\Requests\Servers\StoreServerRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Throwable;

class ServerController extends Controller
{
    public function __construct(private readonly ServerPresenter $presenter) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Server::class);

        /** @var User|null $user */
        $user = $request->user();

        return Inertia::render('servers/index', [
            'servers' => Server::query()
                ->with(['latestMetric', 'latestSnapshot'])
                ->withCount(['applications', 'databases', 'backupSchedules'])
                ->latest('id')
                ->get()
                ->map(fn (Server $server) => $this->presenter->summary($server))->values()->all(),
            'projects' => $user === null ? [] : $user->teams()->orderBy('name')->get(['teams.ulid', 'teams.name'])
                ->map(fn (Team $t) => ['ulid' => $t->ulid, 'name' => $t->name])->values()->all(),
            'can' => ['create' => Gate::allows('create', Server::class)],
        ]);
    }

    public function create(PlatformSettings $settings, ProviderAccountRepository $accounts, ProviderManager $providers, PlanLimitGuard $limits): Response
    {
        Gate::authorize('create', Server::class);

        /** @var Team $team */
        $team = app(CurrentTeam::class)->get();
        $switches = $settings->serverModes();
        $teamAccounts = $accounts->forTeam($team);
        $managedTypes = array_values(array_filter(
            ProviderType::available(),
            fn (ProviderType $type) => $accounts->platformFor($type) !== null,
        ));
        $types = collect([...$managedTypes, ...$teamAccounts->map(fn (ProviderAccount $a) => $a->type)])->unique()->values();

        $catalogErrors = [];
        foreach ($types as $type) {
            if (ProviderRegion::query()->where('provider_type', $type)->where('available', true)->doesntExist()) {
                try {
                    (new SyncProviderCatalog($type))->handle($providers);
                } catch (Throwable $e) {
                    $catalogErrors[$type->value] = $e->getMessage();
                }
            }
        }

        $requirePayment = (bool) $settings->get(PlatformSettingKey::BillingRequirePaymentForManaged);
        $gatewayConfigured = filled(config('cashier.secret'));
        $hasOverdueInvoice = $team->dunning_step !== null && $team->dunning_step !== 'deleted';

        return Inertia::render('servers/create', [
            'modes' => [
                'managed' => $switches['managed'] && $managedTypes !== [],
                'ownProvider' => $switches['ownProvider'],
                'byo' => $switches['byo'],
            ],
            'managedTypes' => array_map(fn (ProviderType $t) => ['value' => $t->value, 'label' => $t->label()], $managedTypes),
            'providerAccounts' => $teamAccounts->map(fn (ProviderAccount $a) => [
                'ulid' => $a->ulid, 'name' => $a->name, 'type' => $a->type->value, 'typeLabel' => $a->type->label(),
            ])->values()->all(),
            'catalog' => $types->mapWithKeys(fn (ProviderType $type) => [$type->value => self::catalog($type)])->all(),
            'catalogErrors' => $catalogErrors,
            'quota' => $limits->quota($team, 'servers'),
            'billingGate' => [
                'required' => $requirePayment,
                'gatewayConfigured' => $gatewayConfigured,
                'hasOverdueInvoice' => $hasOverdueInvoice,
                // Each managed server is paid for at checkout, so any team can buy one, Free included.
                'canProvision' => ! $requirePayment || ($gatewayConfigured && ! $hasOverdueInvoice),
            ],
        ]);
    }

    public function syncCatalog(Request $request, ProviderManager $providers): RedirectResponse
    {
        Gate::authorize('create', Server::class);

        $data = $request->validate([
            'provider_type' => ['required', Rule::enum(ProviderType::class)],
        ]);

        $type = ProviderType::from($data['provider_type']);

        try {
            (new SyncProviderCatalog($type))->handle($providers);
            Inertia::flash('toast', ['type' => 'success', 'message' => "{$type->label()} regions and sizes refreshed."]);
        } catch (Throwable $e) {
            Inertia::flash('toast', ['type' => 'error', 'message' => "Could not sync {$type->label()}: {$e->getMessage()}"]);
        }

        return back();
    }

    public function store(StoreServerRequest $request, CreateServer $createServer, ByoConnection $byo, ManagedServerBilling $billing): HttpResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Team $team */
        $team = app(CurrentTeam::class)->get();

        /** @var array{name: string, provider_type?: string, provider_account?: string, region?: string, size?: string, ipv4?: string, ssh_port?: int|string|null} $input */
        $input = $request->validated();
        $server = $createServer->handle($team, $user, $request->mode(), $input);

        // A monthly managed server is paid for before it's created at the provider.
        if ($server->awaitingPayment()) {
            return Inertia::location($billing->checkoutUrl($server));
        }

        if ($server->mode === ServerMode::Byo) {
            Inertia::flash('byoCommand', $byo->issueCommand($server));
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$server->name} added."]);

        return to_route('servers.show', $server);
    }

    /** Back to Stripe Checkout for a managed server whose first payment didn't go through. */
    public function checkout(Server $server, ManagedServerBilling $billing): HttpResponse
    {
        Gate::authorize('manage', $server);

        return Inertia::location($billing->checkoutUrl($server));
    }

    public function show(Server $server, OperatePresenter $operate, PlanLimitGuard $limits): Response
    {
        Gate::authorize('view', $server);
        $manageDatabases = Gate::allows('create', [DatabaseInstance::class, $server]);

        return Inertia::render('servers/show', [
            'server' => [...$this->presenter->detail($server), ...$operate->serverState($server)],
            'steps' => $this->presenter->steps($server),
            'tasks' => $this->presenter->tasks($server),
            'latestMetric' => $this->presenter->latestMetric($server),
            'apps' => Application::query()->where('server_id', $server->id)->orderBy('name')->get(['ulid', 'name', 'type', 'detected_type'])
                ->map(fn (Application $a) => ['ulid' => $a->ulid, 'name' => $a->name, 'typeLabel' => ($a->detected_type ?? $a->type)->label()])->values()->all(),
            'databases' => $operate->databases($server),
            'databaseUsers' => $operate->databaseUsers($server),
            'cronJobs' => $operate->cronJobs($server),
            'workers' => $operate->workers($server),
            'laravelApps' => $operate->laravelApps($server),
            'cronApps' => $operate->cronApps($server),
            'cronPresets' => CronSchedule::presets(),
            'snapshots' => ServerSnapshot::query()->where('server_id', $server->id)->latest('id')->get()
                ->map(fn (ServerSnapshot $sn) => [
                    'ulid' => $sn->ulid,
                    'name' => $sn->name,
                    'status' => $sn->status,
                    'createdAt' => $sn->created_at->toIso8601String(),
                ])->values()->all(),
            'backupSchedules' => BackupSchedule::query()->with('destination')->where('server_id', $server->id)->latest('id')->get()
                ->map(fn (BackupSchedule $bs) => [
                    'ulid' => $bs->ulid,
                    'frequency' => $bs->frequency,
                    'retentionDays' => $bs->retention_days,
                    'destinationName' => $bs->destination->name,
                    'lastRunAt' => $bs->last_run_at?->toIso8601String(),
                ])->values()->all(),
            'can' => [
                'manage' => Gate::allows('manage', $server),
                'operate' => Gate::allows('operate', $server),
                'manageDatabases' => $manageDatabases,
            ],
            // Databases used and allowed on the team's plan, shown before an add is refused.
            'databaseQuota' => $manageDatabases ? $limits->quota(Team::query()->findOrFail($server->team_id), 'databases') : null,
        ]);
    }

    public function byoCommand(Server $server, ByoConnection $byo): RedirectResponse
    {
        Gate::authorize('manage', $server);
        abort_unless($server->mode === ServerMode::Byo && $server->status === ServerStatus::Pending, 422, 'This server is already connected.');

        Inertia::flash('byoCommand', $byo->issueCommand($server));

        return back();
    }

    public function connect(Request $request, Server $server, ByoConnection $byo): RedirectResponse
    {
        Gate::authorize('manage', $server);
        abort_unless($server->mode === ServerMode::Byo && $server->status === ServerStatus::Pending, 422, 'This server is already connected.');

        $byo->connect($server);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Connecting to your server.']);

        return back();
    }

    /**
     * @return array{regions: array<int, array{slug: string, name: string}>, sizes: array<int, array<string, mixed>>}
     */
    private static function catalog(ProviderType $type): array
    {
        // Sizes sold as managed servers: those with an active plan, and a Stripe price when payment is required.
        $requirePayment = (bool) app(PlatformSettings::class)->get(PlatformSettingKey::BillingRequirePaymentForManaged);
        $managedPlans = ManagedServerPlan::query()->where('provider_type', $type)->where('is_active', true)->get()
            ->filter(fn (ManagedServerPlan $p) => ! $requirePayment || $p->purchasable())->keyBy('size_slug');

        return [
            'regions' => ProviderRegion::query()->where('provider_type', $type)->where('available', true)->orderBy('name')->get()
                ->map(fn (ProviderRegion $r) => ['slug' => $r->slug, 'name' => $r->name])->values()->all(),
            'sizes' => ProviderSize::query()->where('provider_type', $type)->where('available', true)->orderBy('price_monthly')->get()
                ->map(fn (ProviderSize $s) => [
                    'slug' => $s->slug,
                    'name' => $s->name,
                    'cpus' => $s->cpus,
                    'memoryMb' => $s->memory_mb,
                    'diskGb' => $s->disk_gb,
                    'priceMonthly' => $s->price_monthly,
                    // What a managed server of this size costs a month (null: not sold as managed).
                    'managedPriceMonthly' => ($plan = $managedPlans->get($s->slug)) === null ? null : (string) $plan->price_monthly,
                    'managedPlan' => $plan?->name,
                    'currency' => $s->currency,
                    'regions' => $s->regions,
                ])->values()->all(),
        ];
    }
}
