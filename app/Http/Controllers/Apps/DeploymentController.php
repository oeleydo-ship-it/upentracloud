<?php

declare(strict_types=1);

namespace App\Http\Controllers\Apps;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\BuildBoost\Enums\BoostSize;
use App\Domains\BuildBoost\Services\BoostEligibility;
use App\Domains\Deployments\Actions\CancelDeployment;
use App\Domains\Deployments\Actions\QueueDeployment;
use App\Domains\Deployments\Actions\Rollback;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Deployments\Models\DeploymentStage;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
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

    public function rollback(Request $request, Application $app, Deployment $deployment, Rollback $rollback): RedirectResponse
    {
        Gate::authorize('deploy', $app);

        /** @var User $user */
        $user = $request->user();
        $rollback->handle($app, $deployment, $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Rolling back to '.($deployment->commit_sha !== null ? substr($deployment->commit_sha, 0, 7) : 'that release').'.']);

        return $this->done($request, $app);
    }

    public function redeploy(Request $request, Application $app, Deployment $deployment, QueueDeployment $queueDeployment, BoostEligibility $eligibility): RedirectResponse
    {
        Gate::authorize('deploy', $app);

        $input = $request->validate(['boost' => ['sometimes', 'nullable', Rule::in(array_column(BoostSize::cases(), 'value'))]]);
        $boost = BoostSize::tryFrom((string) ($input['boost'] ?? ''));
        if ($boost !== null) {
            $type = $app->effectiveType() ?? $app->type;
            $reason = $eligibility->reason($app, $boost, $type === AppType::Auto ? null : $type);
            if ($reason !== null) {
                throw ValidationException::withMessages(['boost' => $reason]);
            }
        }

        /** @var User $user */
        $user = $request->user();
        $queueDeployment->handle($app, 'redeploy', $user, $deployment->commit_sha, $deployment->commit_message, boost: $boost);
        Inertia::flash('toast', ['type' => 'success', 'message' => $boost !== null
            ? "Redeploying {$app->name} on a {$boost->label()} build machine."
            : "Redeploying {$app->name}."]);

        return $this->done($request, $app);
    }

    /** Cancel now (queued) or stop before the next stage (cloning..building). */
    public function cancel(Request $request, Application $app, Deployment $deployment, CancelDeployment $cancel): RedirectResponse
    {
        Gate::authorize('deploy', $app);

        /** @var User $user */
        $user = $request->user();
        $now = $cancel->handle($deployment, $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => $now
            ? 'Deployment cancelled.'
            : 'Cancelling: the deploy stops after the current step. The live release is not changed.']);

        return back();
    }

    /** Every stage's output as one plain-text file. */
    public function log(Application $app, Deployment $deployment): Response
    {
        Gate::authorize('view', $app);

        $lines = [
            "Deployment {$deployment->ulid} of {$app->name}",
            "Status: {$deployment->status->label()} · branch {$deployment->branch}"
                .($deployment->commit_sha !== null ? ' · commit '.substr($deployment->commit_sha, 0, 12) : ''),
        ];
        if ($deployment->failure_reason !== null) {
            $lines[] = "Failure: {$deployment->failure_reason}";
        }

        foreach ($deployment->stages()->get() as $stage) {
            $lines[] = '';
            $lines[] = "===== {$stage->stage->label()} ({$stage->status->value}) =====";
            $lines[] = rtrim($stage->output);
        }

        $text = implode("\n", $lines)."\n";

        return response($text, 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$app->slug.'-'.$deployment->ulid.'.log"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Back to the page the action came from when asked (the Deployment Center), else the app. */
    private function done(Request $request, Application $app): RedirectResponse
    {
        return $request->boolean('stay') ? back() : to_route('apps.show', $app);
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
