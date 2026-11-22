<?php

declare(strict_types=1);

namespace App\Http\Controllers\Apps;

use App\Domains\Applications\Actions\CreateApplication;
use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Presenters\ApplicationPresenter;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Http\Controllers\Controller;
use App\Http\Requests\Apps\StoreAppRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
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

    public function create(): Response
    {
        Gate::authorize('create', Application::class);

        return Inertia::render('apps/create', [
            'servers' => Server::query()->where('status', ServerStatus::Ready)->orderBy('name')->get()
                ->map(fn (Server $s) => ['ulid' => $s->ulid, 'name' => $s->name])->values()->all(),
            'types' => array_map(fn (AppType $t) => ['value' => $t->value, 'label' => $t->label()], AppType::cases()),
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

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$app->name} created."]);

        return to_route('apps.show', $app);
    }

    public function show(Request $request, Application $app): Response
    {
        Gate::authorize('view', $app);

        /** @var User $user */
        $user = $request->user();

        return Inertia::render('apps/show', [
            'app' => $this->presenter->detail($app),
            'environment' => $this->presenter->environment($app, $user->can('viewSecrets', $app)),
            'can' => [
                'update' => $user->can('update', $app),
                'deploy' => $user->can('deploy', $app),
            ],
        ]);
    }
}
