<?php

declare(strict_types=1);

namespace App\Http\Controllers\Apps\Security;

use App\Domains\Applications\Models\Application;
use App\Domains\WordPressSecurity\Actions\QueuePluginAction;
use App\Domains\WordPressSecurity\Models\WpSecurityAction;
use App\Domains\WordPressSecurity\Presenters\SecurityPresenter;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** The security plugin manager and the history of changes. */
class SecurityPluginController extends Controller
{
    public function __construct(private readonly SecurityPresenter $presenter) {}

    public function index(Application $app): JsonResponse
    {
        Gate::authorize('view', $app);
        SecurityController::wordpressOnly($app);

        $running = $this->presenter->activeAction($app);

        return response()->json([
            'plugins' => $this->presenter->plugins($app),
            'runningAction' => $running !== null ? $this->presenter->action($running) : null,
        ]);
    }

    public function act(Request $request, Application $app, string $slug, string $action, QueuePluginAction $queue): JsonResponse
    {
        Gate::authorize('update', $app);
        SecurityController::wordpressOnly($app);

        $request->validate(['confirm_conflicts' => ['sometimes', 'boolean']]);
        $confirm = $request->boolean('confirm_conflicts');

        /** @var User $user */
        $user = $request->user();

        return response()->json(['action' => $this->presenter->action($queue->handle($app, $user, $slug, $action, $confirm))], 201);
    }

    public function actions(Application $app): JsonResponse
    {
        Gate::authorize('view', $app);
        SecurityController::wordpressOnly($app);

        return response()->json(
            WpSecurityAction::query()->where('application_id', $app->id)->latest('id')->paginate(20)
                ->through(fn (WpSecurityAction $a) => $this->presenter->action($a)),
        );
    }

    public function action(Application $app, string $action): JsonResponse
    {
        Gate::authorize('view', $app);
        SecurityController::wordpressOnly($app);

        $record = WpSecurityAction::query()->where('application_id', $app->id)->where('ulid', $action)->firstOrFail();

        return response()->json(['action' => $this->presenter->action($record)]);
    }
}
