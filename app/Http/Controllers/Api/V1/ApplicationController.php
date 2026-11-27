<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Presenters\ApplicationPresenter;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ApplicationController extends Controller
{
    public function index(Request $request, ApplicationPresenter $presenter): JsonResponse
    {
        abort_unless($request->user()?->tokenCan('read') ?? false, 403, 'Token lacks read ability.');
        Gate::authorize('viewAny', Application::class);

        $apps = Application::query()
            ->with(['server', 'domains'])
            ->latest('id')
            ->paginate(25)
            ->through(fn (Application $app) => $presenter->summary($app));

        return response()->json([
            'data' => $apps->items(),
            'meta' => [
                'currentPage' => $apps->currentPage(),
                'lastPage' => $apps->lastPage(),
                'total' => $apps->total(),
            ],
        ]);
    }

    public function show(Request $request, Application $application, ApplicationPresenter $presenter): JsonResponse
    {
        abort_unless($request->user()?->tokenCan('read') ?? false, 403, 'Token lacks read ability.');
        Gate::authorize('view', $application);

        $application->load(['server', 'domains', 'templateInstall.template']);

        return response()->json(['data' => $presenter->detail($application)]);
    }
}
