<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Presenters\ApplicationPresenter;
use App\Domains\Deployments\Actions\QueueDeployment;
use App\Domains\Deployments\Actions\Rollback;
use App\Domains\Deployments\Models\Deployment;
use App\Http\Controllers\Api\V1\Concerns\PaginatesResponses;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class DeploymentController extends Controller
{
    use PaginatesResponses;

    public function index(Request $request, Application $application, ApplicationPresenter $presenter): JsonResponse
    {
        Gate::authorize('view', $application);

        return $this->paginated(
            $request,
            $application->deployments()->latest('id'),
            $presenter->deploymentRow($application),
        );
    }

    public function deploy(Request $request, Application $application, QueueDeployment $queueDeployment): JsonResponse
    {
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
