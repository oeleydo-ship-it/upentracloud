<?php

declare(strict_types=1);

namespace App\Http\Controllers\Apps;

use App\Domains\Ai\Exceptions\AiException;
use App\Domains\Ai\Services\AiConfig;
use App\Domains\Ai\Services\DeploymentAssistant;
use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Models\Deployment;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class AiAssistantController extends Controller
{
    public function analyze(
        Request $request,
        Application $app,
        AiConfig $config,
        DeploymentAssistant $assistant,
    ): JsonResponse {
        Gate::authorize('view', $app);

        if (! $config->isReady()) {
            return response()->json([
                'message' => 'AI Deployment Assistant is not configured yet. Ask a Superadmin to enable it and set an API key in Platform Settings → AI Assistant.',
                'configured' => false,
            ], 503);
        }

        $validated = $request->validate([
            'deployment' => ['nullable', 'string', 'max:40'],
        ]);

        $deployment = $this->resolveDeployment($app, $validated['deployment'] ?? null);

        try {
            $analysis = $assistant->analyze($app, $deployment);
        } catch (AiException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'configured' => true,
            ], 502);
        }

        return response()->json([
            'analysis' => $analysis,
            'deploymentUlid' => $deployment?->ulid,
            'model' => $config->model(),
        ]);
    }

    public function chat(
        Request $request,
        Application $app,
        AiConfig $config,
        DeploymentAssistant $assistant,
    ): JsonResponse {
        Gate::authorize('view', $app);

        if (! $config->isReady()) {
            return response()->json([
                'message' => 'AI Deployment Assistant is not configured yet. Ask a Superadmin to enable it and set an API key in Platform Settings → AI Assistant.',
                'configured' => false,
            ], 503);
        }

        $validated = $request->validate([
            'question' => ['required', 'string', 'min:2', 'max:2000'],
            'deployment' => ['nullable', 'string', 'max:40'],
            'history' => ['sometimes', 'array', 'max:10'],
            'history.*.role' => ['required', 'string', 'in:user,assistant'],
            'history.*.content' => ['required', 'string', 'max:4000'],
        ]);

        $deployment = $this->resolveDeployment($app, $validated['deployment'] ?? null);

        /** @var list<array{role: 'user'|'assistant', content: string}> $history */
        $history = array_values(array_map(
            fn (array $item) => [
                'role' => $item['role'] === 'assistant' ? 'assistant' : 'user',
                'content' => (string) $item['content'],
            ],
            $validated['history'] ?? [],
        ));

        try {
            $reply = $assistant->ask($app, (string) $validated['question'], $deployment, $history);
        } catch (AiException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'configured' => true,
            ], 502);
        }

        return response()->json([
            'reply' => $reply,
            'model' => $config->model(),
        ]);
    }

    private function resolveDeployment(Application $app, ?string $ulid): ?Deployment
    {
        if ($ulid === null || trim($ulid) === '') {
            return $app->deployments()->latest('id')->first();
        }

        return $app->deployments()->where('ulid', trim($ulid))->first()
            ?? $app->deployments()->latest('id')->first();
    }
}
