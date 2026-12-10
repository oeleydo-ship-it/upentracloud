<?php

declare(strict_types=1);

namespace App\Http\Controllers\SourceControl;

use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Services\SecurityEventRecorder;
use App\Domains\Deployments\Actions\QueueDeployment;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * GitHub push webhooks. Public and CSRF-exempt, so the per-app HMAC signature is the
 * only proof the request came from GitHub; nothing is read from the payload until it
 * checks out. Apps are looked up with the team scope bypassed (there's no session).
 */
class GitHubWebhookController extends Controller
{
    public function __invoke(Request $request, string $ulid, QueueDeployment $queueDeployment, SecurityEventRecorder $security): JsonResponse
    {
        $app = Application::withoutTeamScope()->where('ulid', $ulid)->first();

        if ($app === null) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $signature = (string) $request->header('X-Hub-Signature-256', '');
        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $app->webhook_secret);

        if (! hash_equals($expected, $signature)) {
            $security->record('webhook.rejected', null, ['app' => $app->ulid, 'event' => (string) $request->header('X-GitHub-Event', '')]);

            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        // A captured, validly signed delivery could be replayed to trigger deploys, so each
        // delivery ID is accepted once per app for a day. GitHub's own "Redeliver" reuses the
        // ID and gets the same answer, unless the delivery failed or was over the plan's
        // deploys: then the ID is released so a Redeliver can try again.
        $delivery = trim((string) $request->header('X-GitHub-Delivery', ''));

        if ($delivery === '' || strlen($delivery) > 100) {
            return response()->json(['message' => 'Missing delivery ID.'], 400);
        }

        $deliveryKey = "github-delivery:{$app->id}:{$delivery}";

        if (! Cache::add($deliveryKey, true, now()->addDay())) {
            return response()->json([
                'status' => 'duplicate',
                'message' => "Already received this delivery. GitHub's Redeliver reuses the delivery ID, so push again or deploy from the panel.",
            ]);
        }

        $event = (string) $request->header('X-GitHub-Event', '');

        if ($event === 'ping') {
            return response()->json(['status' => 'pong']);
        }

        $sha = (string) $request->json('after', '');

        if ($event !== 'push'
            || $request->json('ref') !== "refs/heads/{$app->branch}"
            || $request->json('deleted') === true
            || preg_match('/^[0-9a-f]{40}$/', $sha) !== 1
            || trim($sha, '0') === '') {
            return response()->json(['status' => 'ignored'], 202);
        }

        $message = $request->json('head_commit.message');

        // Manual deploys: keep the commit so the app page can offer it, deploy nothing.
        if (! $app->auto_deploy) {
            $app->forceFill([
                'pending_commit_sha' => $sha,
                'pending_commit_message' => is_string($message) ? Str::limit(strtok($message, "\n") ?: '', 490) : null,
                'pending_commit_at' => now(),
            ])->save();

            return response()->json(['status' => 'recorded'], 202);
        }

        try {
            $deployment = $queueDeployment->handle($app, 'push', sha: $sha, message: is_string($message) ? $message : null);
        } catch (ValidationException $e) {
            // Over the plan's monthly deploys: GitHub gets an answer, not an error to retry.
            Cache::forget($deliveryKey);

            return response()->json(['status' => 'skipped', 'skipped' => collect($e->errors())->flatten()->first()], 202);
        } catch (Throwable $e) {
            Cache::forget($deliveryKey);

            throw $e;
        }

        return response()->json(['status' => 'queued', 'deployment' => $deployment->ulid], 202);
    }
}
