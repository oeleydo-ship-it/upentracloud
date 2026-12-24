<?php

declare(strict_types=1);

namespace App\Http\Controllers\Apps;

use App\Domains\Ai\Services\AiConfig;
use App\Domains\Applications\Actions\ChangeRepository;
use App\Domains\Applications\Actions\CreateApplication;
use App\Domains\Applications\Actions\DeleteApplication;
use App\Domains\Applications\Actions\UpdateApplication;
use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Presenters\ApplicationPresenter;
use App\Domains\Applications\Services\PhpRuntimeService;
use App\Domains\Billing\Services\PlanLimitGuard;
use App\Domains\BuildBoost\Enums\BoostSize;
use App\Domains\BuildBoost\Presenters\BuildBoostPresenter;
use App\Domains\BuildBoost\Services\BoostEligibility;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Scheduling\Models\CronJob;
use App\Domains\Scheduling\Services\CronSchedule;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Presenters\OperatePresenter;
use App\Domains\SourceControl\Services\GitHubAccounts;
use App\Domains\SourceControl\Services\GitHubOAuth;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Http\Controllers\Controller;
use App\Http\Requests\Apps\StoreAppRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AppController extends Controller
{
    public function __construct(private readonly ApplicationPresenter $presenter) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Application::class);

        /** @var User $user */
        $user = $request->user();
        $team = app(CurrentTeam::class)->get();

        $query = Application::query()->with(['server', 'templateInstall.template'])->latest('id');
        if ($team !== null && $user->isRestrictedToAssignedSites($team)) {
            $query->whereIn('id', $user->assignedApplicationIds($team));
        }

        $removals = Application::onlyTrashed()->with('server')->latest('deleted_at');
        if ($team !== null && $user->isRestrictedToAssignedSites($team)) {
            $removals->whereIn('id', $user->assignedApplicationIds($team));
        }

        return Inertia::render('apps/index', [
            'apps' => $query->get()
                ->map(fn (Application $a) => $this->presenter->summary($a))->values()->all(),
            // Deleted apps whose files and databases are still being removed from the server.
            'removals' => $removals->get()->map(fn (Application $a): array => [
                'ulid' => $a->ulid,
                'name' => $a->name,
                'path' => $a->path(),
                'server' => $a->server?->name,
                'deletedAt' => $a->deleted_at?->toIso8601String(),
                'error' => $a->removal_error,
                'failedAt' => $a->removal_failed_at?->toIso8601String(),
                'canRetry' => $user->can('delete', $a),
            ])->values()->all(),
            'can' => ['create' => Gate::allows('create', Application::class)],
        ]);
    }

    /** Tries again to remove a deleted app's files, processes and databases from its server. */
    public function retryRemoval(Application $app): RedirectResponse
    {
        Gate::authorize('delete', $app);
        abort_unless($app->trashed(), 404);

        $app->forceFill(['removal_error' => null, 'removal_failed_at' => null])->save();
        DeleteApplication::dispatchRemoval($app);
        Inertia::flash('toast', ['type' => 'success', 'message' => "Removing {$app->name} from its server again."]);

        return to_route('apps.index');
    }

    public function create(Request $request, GitHubAccounts $accounts, PlanLimitGuard $limits): Response
    {
        Gate::authorize('create', Application::class);

        /** @var User $user */
        $user = $request->user();
        /** @var Team $team */
        $team = app(CurrentTeam::class)->get();
        $github = $accounts->for($user);

        return Inertia::render('apps/create', [
            'servers' => Server::query()->where('status', ServerStatus::Ready)->withCount('applications')->orderBy('name')->get()
                ->map(fn (Server $s) => [
                    'ulid' => $s->ulid,
                    'name' => $s->name,
                    'provider' => $s->provider_type?->value,
                    'region' => $s->region,
                    'size' => $s->size,
                    'ipv4' => $s->ipv4,
                    'apps' => (int) $s->applications_count,
                    'postgresInstalled' => $s->postgres_installed_at !== null,
                    'canInstallPostgres' => $user->can('create', [DatabaseInstance::class, $s]),
                ])->values()->all(),
            'types' => array_map(fn (AppType $t) => ['value' => $t->value, 'label' => $t->label()], AppType::cases()),
            'github' => $github === null ? null : ['username' => $github->username],
            'githubAvailable' => app(GitHubOAuth::class)->repositoriesEnabled(),
            'quota' => $limits->quota($team, 'apps'),
        ]);
    }

    public function store(StoreAppRequest $request, CreateApplication $createApplication): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Team $team */
        $team = app(CurrentTeam::class)->get();

        /** @var array{name: string, server: string, type: string, repository_url: string, repository_full_name?: string|null, branch: string, database?: string|null} $input */
        $input = $request->validated();

        if (($input['database'] ?? null) === 'postgresql') {
            $this->refuseMissingPostgres($user, $input['server']);
        }

        $app = $createApplication->handle($team, $user, $input);

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$app->name} created. Deploy it when you're ready."]);

        return to_route('apps.show', $app);
    }

    /** The first deploy installs PostgreSQL when it's missing, which only someone who manages databases may start. */
    private function refuseMissingPostgres(User $user, string $serverUlid): void
    {
        $server = Server::query()->where('ulid', $serverUlid)->first();

        if ($server !== null && $server->postgres_installed_at === null && $user->cannot('create', [DatabaseInstance::class, $server])) {
            throw ValidationException::withMessages(['database' => "PostgreSQL isn't installed on {$server->name}. Ask someone who manages its databases to install it from the server's Databases tab, or choose another database."]);
        }
    }

    public function show(Request $request, Application $app, PlanLimitGuard $limits): Response
    {
        Gate::authorize('view', $app);
        $app->loadMissing(['server', 'templateInstall.template']);

        /** @var User $user */
        $user = $request->user();

        $viewSecrets = $user->can('viewSecrets', $app);
        $canDeploy = $user->can('deploy', $app);
        $canManageDomains = $user->can('manageDomains', $app);

        return Inertia::render('apps/show', [
            'app' => $this->presenter->detail($app, $viewSecrets),
            'staging' => StagingController::details($app, $user),
            'latestDeployment' => $this->presenter->latestDeployment($app),
            'deployments' => $this->presenter->deployments($app),
            'domains' => $this->presenter->domains($app),
            'uptime' => $this->presenter->uptime($app),
            'environment' => $this->presenter->environment($app, $viewSecrets),
            'cron' => $this->cron($app, $user),
            'buildBoost' => app(BuildBoostPresenter::class)->forApp($app),
            'aiAssistantAvailable' => app(AiConfig::class)->isReady(),
            'types' => array_map(fn (AppType $t) => ['value' => $t->value, 'label' => $t->label()], AppType::cases()),
            // The monthly deploy quota, so the page can say why Deploy now is refused.
            'deployQuota' => $canDeploy ? $limits->quota(Team::query()->findOrFail($app->team_id), 'deploys') : null,
            // Custom domains used and allowed, shown before an add is refused.
            'domainQuota' => $canManageDomains ? $limits->quota(Team::query()->findOrFail($app->team_id), 'domains') : null,
            'cloneServers' => Server::query()
                ->where('status', ServerStatus::Ready)
                ->orderBy('name')
                ->get(['ulid', 'name', 'ipv4', 'region'])
                ->map(fn (Server $s): array => [
                    'ulid' => $s->ulid,
                    'name' => $s->name,
                    'ipv4' => $s->ipv4,
                    'region' => $s->region,
                ])->values()->all(),
            'can' => [
                'create' => $user->can('create', Application::class),
                'update' => $user->can('update', $app),
                'deploy' => $canDeploy,
                'manageDomains' => $canManageDomains,
                'delete' => $user->can('delete', $app),
            ],
        ]);
    }

    /**
     * The app's cron jobs (its Laravel scheduler, or any job that runs in its folder) and the
     * server-level settings the Cron tab needs. Jobs are stored per server, so the form posts
     * to the server's cron routes and needs the manage permission on the server.
     *
     * @return array<string, mixed>|null
     */
    private function cron(Application $app, User $user): ?array
    {
        $server = $app->server;
        if (! $server instanceof Server) {
            return null;
        }

        $jobs = collect(app(OperatePresenter::class)->cronJobs($server))
            ->filter(fn (array $job) => $job['applicationUlid'] === $app->ulid || str_contains((string) $job['command'], $app->path()))
            ->values()->all();

        $hasScheduler = CronJob::query()->where('application_id', $app->id)->exists();

        return [
            'serverUlid' => $server->ulid,
            'serverName' => $server->name,
            'jobs' => $jobs,
            'presets' => CronSchedule::presets(),
            'app' => OperatePresenter::cronApp($app),
            'laravelApps' => $app->type === AppType::Laravel
                ? [['ulid' => $app->ulid, 'name' => $app->name, 'hasScheduler' => $hasScheduler]]
                : [],
            'outOfSync' => $server->crontab_out_of_sync_at !== null,
            'canManage' => $user->can('manage', $server),
        ];
    }

    public function update(Request $request, Application $app, UpdateApplication $updateApplication): RedirectResponse
    {
        Gate::authorize('update', $app);

        $isTemplate = $app->isTemplate();

        $supportsPhp = PhpRuntimeService::supports($app);
        $allowedPhpVersions = PhpRuntimeService::allowedVersions($app);

        $input = $request->validate([
            'php_version' => [Rule::prohibitedIf($allowedPhpVersions === []), 'nullable', 'string', Rule::in($allowedPhpVersions)],
            'php_memory_limit' => [Rule::prohibitedIf(! $supportsPhp), 'nullable', 'string', Rule::in(PhpRuntimeService::MEMORY_LIMITS)],
            'name' => ['sometimes', 'required', 'string', 'max:50'],
            // The repository card (updateRepository) changes the branch; older clients still send it here.
            'branch' => ['sometimes', 'required', 'string', 'max:200', 'regex:'.StoreAppRequest::BRANCH],
            'auto_deploy' => [$isTemplate ? 'sometimes' : 'required', 'boolean'],
            'health_check_path' => ['sometimes', 'required', 'string', 'max:200', 'regex:/^\/[A-Za-z0-9._~\/?=&%-]*$/'],
            'type' => [$isTemplate ? 'sometimes' : 'required', Rule::enum(AppType::class)],
            'web_directory' => ['sometimes', 'nullable', 'string', 'max:100', 'regex:/^(?!.*\.\.)[A-Za-z0-9_.\/-]*$/'],
            'deploy_script' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'build_command' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'start_command' => ['sometimes', 'nullable', 'string', 'max:1000'],
            // Relative to the repository, no `..`: the folder it is in is the build context.
            'dockerfile_path' => ['sometimes', 'nullable', 'string', 'max:200', 'regex:/^(?!\/)(?!.*(^|\/)\.\.(\/|$))[A-Za-z0-9_.\/-]+$/'],
            'container_port' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:65535'],
            'build_with' => ['sometimes', 'nullable', Rule::in(Application::BUILD_WITH)],
            'build_boost' => ['sometimes', 'nullable', Rule::in(array_column(BoostSize::cases(), 'value'))],
            'client_max_body_size' => ['sometimes', 'string', Rule::in(['16m', '32m', '64m', '128m', '256m', '512m', '1024m'])],
            'proxy_read_timeout' => ['sometimes', 'integer', 'min:30', 'max:900'],
            'force_https' => ['sometimes', 'boolean'],
            'security_headers' => ['sometimes', 'boolean'],
            'maintenance_mode' => ['sometimes', 'boolean'],
            'basic_auth_enabled' => ['sometimes', 'boolean'],
            'basic_auth_user' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/'],
            'basic_auth_password' => ['sometimes', 'nullable', 'string', 'min:6', 'max:120'],
        ], [
            'branch.regex' => "That isn't a valid branch name.",
            'health_check_path.regex' => 'Use a path that starts with /, like /up.',
            'web_directory.regex' => 'Use a safe relative directory path like public or dist.',
            'basic_auth_user.regex' => 'Use letters, numbers, dots, dashes or underscores.',
        ]);

        $this->refuseIneligibleBoost($app, $input['build_boost'] ?? null);

        $reloadedLive = $updateApplication->handle($app, $input);

        $message = $reloadedLive
            ? 'Settings saved. Nginx reloaded on '.$app->server->name.'.'
            : 'Settings saved.';
        if ($isTemplate && ($app->wasChanged(['php_version', 'php_memory_limit'])
            || ($app->wasChanged('client_max_body_size') && ($app->php_version !== null || $app->php_memory_limit !== null)))) {
            $message .= ' Deploy this site to apply the PHP settings.';
        } elseif (! $isTemplate && $app->wasChanged('php_version')) {
            $message .= ' Redeploy to bind Composer, Artisan, workers, and cron to PHP '.$app->phpVersion().'.';
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }

    /** The repository address, branch and (write-only) access token the next deploy clones. */
    public function updateRepository(Request $request, Application $app, ChangeRepository $changeRepository): RedirectResponse
    {
        Gate::authorize('update', $app);

        if ($app->isTemplate()) {
            throw ValidationException::withMessages(['repository_url' => 'Marketplace apps are installed from a template, not a repository.']);
        }

        /** @var array{repository_url: string, branch: string, repository_token?: string|null, clear_token?: bool} $input */
        $input = $request->validate([
            'repository_url' => ['required', 'string', 'max:500', 'regex:'.StoreAppRequest::REPOSITORY_URL],
            'branch' => ['required', 'string', 'max:200', 'regex:'.StoreAppRequest::BRANCH],
            // Printable characters, no spaces: what Git hosts issue. 8+ so deploy logs can mask it.
            'repository_token' => ['nullable', 'string', 'min:8', 'max:500', 'regex:/^[\x21-\x7E]+$/'],
            'clear_token' => ['sometimes', 'boolean'],
        ], [
            'repository_url.regex' => 'Use an https:// or git@ address of a Git repository.',
            'branch.regex' => "That isn't a valid branch name.",
            'repository_token.regex' => 'Paste the token without spaces.',
        ]);

        /** @var User $user */
        $user = $request->user();
        $notes = $changeRepository->handle($app, $user, $input);

        Inertia::flash('toast', [
            'type' => $notes === [] ? 'success' : 'warning',
            'message' => trim('Repository saved. The next deploy clones '.$app->branch.' from it. '.implode(' ', $notes)),
        ]);

        return back();
    }

    /** Just the Build boost setting, for "Always use Build boost" under a failed deploy. */
    public function updateBuildBoost(Request $request, Application $app): RedirectResponse
    {
        Gate::authorize('update', $app);

        $input = $request->validate(['build_boost' => ['present', 'nullable', Rule::in(array_column(BoostSize::cases(), 'value'))]]);
        $this->refuseIneligibleBoost($app, $input['build_boost']);
        $app->forceFill(['build_boost' => BoostSize::tryFrom((string) ($input['build_boost'] ?? ''))])->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => $app->build_boost !== null
            ? "Every deploy of {$app->name} now builds on a {$app->build_boost->label()} build machine."
            : 'Build boost turned off.']);

        return back();
    }

    /** Turning boost on (or changing its size) must be possible now, or every deploy would fail. */
    private function refuseIneligibleBoost(Application $app, mixed $value): void
    {
        $size = BoostSize::tryFrom((string) ($value ?? ''));
        if ($size === null || $size === $app->build_boost) {
            return;
        }

        $type = $app->effectiveType() ?? $app->type;
        $reason = app(BoostEligibility::class)->reason($app, $size, $type === AppType::Auto ? null : $type);
        if ($reason !== null) {
            throw ValidationException::withMessages(['build_boost' => $reason]);
        }
    }

    public function destroy(Request $request, Application $app, DeleteApplication $deleteApplication): RedirectResponse
    {
        Gate::authorize('delete', $app);

        $request->validate(['confirm' => ['required', 'string', Rule::in([$app->name])]], [
            'confirm.in' => "Type the app's name to delete it.",
        ]);

        /** @var User $user */
        $user = $request->user();
        $deleteApplication->handle($app, $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$app->name} deleted."]);

        return to_route('apps.index');
    }
}
