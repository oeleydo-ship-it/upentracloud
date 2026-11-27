<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Presenters\ApplicationPresenter;
use App\Domains\Deployments\Actions\QueueDeployment;
use App\Domains\Deployments\Actions\Rollback;
use App\Domains\Deployments\Models\Deployment;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class DeploymentController extends Controller
{
    public function index(Request $request, Application $application, ApplicationPresenter $presenter): JsonResponse
    {
        abort_unless($request->user()?->tokenCan('read') ?? false, 403, 'Token lacks read ability.');
        Gate::authorize('view', $application);

        return response()->json(['data' => $presenter->deployments($application)]);
    }

    public function deploy(Request $request, Application $application, QueueDeployment $queueDeployment): JsonResponse
    {
        abort_unless($request->user()?->tokenCan('deploy') ?? false, 403, 'Token lacks deploy ability.');
        Gate::authorize('deploy', $application);

        /** @var User $user */
        $user = $request->user();
        $deployment = $queueDeployment->handle($application, 'api', $user);

        return response()->json([
            'message' => "Deploying {$application->name}.",
            'data' => [
                'ulid' => $deployment->ulid,
                'status' => $deployment->status->value,
                'branch' => $deployment->branch,
            ],
        ], 202);
    }

    public function rollback(Request $request, Application $application, Deployment $deployment, Rollback $rollback): JsonResponse
    {
        abort_unless($request->user()?->tokenCan('deploy') ?? false, 403, 'Token lacks deploy ability.');
        Gate::authorize('deploy', $application);

        /** @var User $user */
        $user = $request->user();
        $newDeployment = $rollback->handle($application, $deployment, $user);

        return response()->json([
            'message' => "Rolling back {$application->name}.",
            'data' => [
                'ulid' => $newDeployment->ulid,
                'status' => $newDeployment->status->value,
            ],
        ], 202);
    }
}
