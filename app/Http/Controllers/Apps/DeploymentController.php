<?php

declare(strict_types=1);

namespace App\Http\Controllers\Apps;

use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Actions\QueueDeployment;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Deployments\Models\DeploymentStage;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class DeploymentController extends Controller
{
    public function store(Request $request, Application $app, QueueDeployment $queueDeployment): RedirectResponse
    {
        Gate::authorize('deploy', $app);

        /** @var User $user */
        $user = $request->user();
        $queueDeployment->handle($app, 'manual', $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => "Deploying {$app->name}."]);

        return to_route('apps.show', $app);
    }

    /** One deployment with each stage's status and output, for the live track's log. */
    public function show(Application $app, Deployment $deployment): JsonResponse
    {
        Gate::authorize('view', $app);

        return response()->json(['deployment' => [
            'ulid' => $deployment->ulid,
            'status' => $deployment->status->value,
            'trigger' => $deployment->trigger,
            'commitSha' => $deployment->commit_sha,
            'commitMessage' => $deployment->commit_message,
            'failureReason' => $deployment->failure_reason,
            'startedAt' => $deployment->started_at?->toIso8601String(),
            'finishedAt' => $deployment->finished_at?->toIso8601String(),
            'stages' => $deployment->stages()->get()->map(fn (DeploymentStage $stage) => [
                'stage' => $stage->stage->value,
                'status' => $stage->status->value,
                'output' => $stage->output,
                'startedAt' => $stage->started_at?->toIso8601String(),
                'finishedAt' => $stage->finished_at?->toIso8601String(),
            ])->values()->all(),
        ]]);
    }
}
