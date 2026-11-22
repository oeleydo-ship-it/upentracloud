<?php

declare(strict_types=1);

namespace App\Http\Controllers\Apps;

use App\Domains\Applications\Actions\CreateApplication;
use App\Domains\Applications\Actions\DeleteApplication;
use App\Domains\Applications\Actions\UpdateApplication;
use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Presenters\ApplicationPresenter;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\SourceControl\Services\GitHubAccounts;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Http\Controllers\Controller;
use App\Http\Requests\Apps\StoreAppRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class AppController extends Controller
{
    public function __construct(private readonly ApplicationPresenter $presenter) {}

    public function index(): Response
    {
        Gate::authorize('viewAny', Application::class);

        return Inertia::render('apps/index', [
            'apps' => Application::query()->with('server')->latest('id')->get()
                ->map(fn (Application $a) => $this->presenter->summary($a))->values()->all(),
            'can' => ['create' => Gate::allows('create', Application::class)],
        ]);
    }

    public function create(Request $request, GitHubAccounts $accounts): Response
    {
        Gate::authorize('create', Application::class);

        /** @var User $user */
        $user = $request->user();
        $github = $accounts->for($user);

        return Inertia::render('apps/create', [
            'servers' => Server::query()->where('status', ServerStatus::Ready)->orderBy('name')->get()
                ->map(fn (Server $s) => ['ulid' => $s->ulid, 'name' => $s->name])->values()->all(),
            'types' => array_map(fn (AppType $t) => ['value' => $t->value, 'label' => $t->label()], AppType::cases()),
            'github' => $github === null ? null : ['username' => $github->username],
        ]);
    }

    public function store(StoreAppRequest $request, CreateApplication $createApplication): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Team $team */
        $team = app(CurrentTeam::class)->get();

        /** @var array{name: string, server: string, type: string, repository_url: string, repository_full_name?: string|null, branch: string} $input */
        $input = $request->validated();
        $app = $createApplication->handle($team, $user, $input);

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$app->name} created. Deploy it when you're ready."]);

        return to_route('apps.show', $app);
    }

    public function show(Request $request, Application $app): Response
    {
        Gate::authorize('view', $app);

        /** @var User $user */
        $user = $request->user();

        return Inertia::render('apps/show', [
            'app' => $this->presenter->detail($app),
            'latestDeployment' => $this->presenter->latestDeployment($app),
            'deployments' => $this->presenter->deployments($app),
            'domains' => $this->presenter->domains($app),
            'environment' => $this->presenter->environment($app, $user->can('viewSecrets', $app)),
            'types' => array_map(fn (AppType $t) => ['value' => $t->value, 'label' => $t->label()], AppType::cases()),
            'can' => [
                'update' => $user->can('update', $app),
                'deploy' => $user->can('deploy', $app),
                'manageDomains' => $user->can('manageDomains', $app),
                'delete' => $user->can('delete', $app),
            ],
        ]);
    }

    public function update(Request $request, Application $app, UpdateApplication $updateApplication): RedirectResponse
    {
        Gate::authorize('update', $app);

        /** @var array{branch: string, auto_deploy: bool, health_check_path: string, type: string} $input */
        $input = $request->validate([
            'branch' => ['required', 'string', 'max:200', 'regex:'.StoreAppRequest::BRANCH],
            'auto_deploy' => ['required', 'boolean'],
            'health_check_path' => ['required', 'string', 'max:200', 'regex:/^\/[A-Za-z0-9._~\/?=&%-]*$/'],
            'type' => ['required', Rule::enum(AppType::class)],
        ], [
            'branch.regex' => "That isn't a valid branch name.",
            'health_check_path.regex' => 'Use a path that starts with /, like /up.',
        ]);

        $updateApplication->handle($app, $input);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Settings saved. They apply to the next deploy.']);

        return back();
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
