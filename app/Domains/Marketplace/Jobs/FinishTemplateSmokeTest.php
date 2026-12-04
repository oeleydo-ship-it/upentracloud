<?php

declare(strict_types=1);

namespace App\Domains\Marketplace\Jobs;

use App\Domains\Applications\Actions\DeleteApplication;
use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Marketplace\Models\TemplateSmokeRun;
use App\Domains\Shared\Support\Shell;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Teams\Models\Team;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Waits for a smoke app's deploy (checking every 30 seconds), then asks its sign-in page for
 * an answer from the server itself, records the result, deletes the app and starts the next
 * template. The app is deleted and the batch moves on even when a step throws.
 */
final class FinishTemplateSmokeTest implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** On top of the template's own ready_timeout: pulling images and the first boot. */
    public const GRACE_SECONDS = 900;

    public int $tries = 1;

    public int $timeout = 120;

    /** @param  list<int>  $remaining */
    public function __construct(public readonly int $runId, public readonly array $remaining)
    {
        $this->onConnection((string) config('queue.long_connection'));
    }

    /** The worker gave up on this job (killed, timed out): fail its run, remove its app, go on. */
    public function failed(?Throwable $e): void
    {
        $run = TemplateSmokeRun::query()->find($this->runId);

        if ($run === null || $run->status !== 'running') {
            return;
        }

        self::abandon($run, 'The check stopped: '.($e?->getMessage() ?? 'the job was stopped.'));
        StartTemplateSmokeTest::next($run->batch, $this->remaining);
    }

    /** Fails a run and deletes its smoke app, if it has one. */
    public static function abandon(TemplateSmokeRun $run, string $message): void
    {
        $run->finish('failed', $message);
        $app = $run->application_id === null ? null : Application::withoutTeamScope()->find($run->application_id);

        if ($app !== null) {
            rescue(fn () => app(DeleteApplication::class)->handle($app, Team::query()->findOrFail($app->team_id)->owner), report: true);
            $run->forceFill(['application_id' => null])->save();
        }
    }

    public function handle(SshService $ssh, DeleteApplication $delete): void
    {
        $run = TemplateSmokeRun::query()->with('template')->find($this->runId);

        if ($run === null) {
            return;
        }

        $app = $run->application_id === null ? null : Application::withoutTeamScope()->find($run->application_id);

        try {
            $deployment = $app === null ? null : Deployment::withoutTeamScope()->where('application_id', $app->id)->latest('id')->first();

            if ($app === null || $deployment === null) {
                $run->finish('failed', 'The smoke app disappeared before its deploy finished.');
            } elseif (! $deployment->status->isFinished()) {
                if ($run->started_at->diffInSeconds(now()) < $run->template->ready_timeout + self::GRACE_SECONDS) {
                    self::dispatch($run->id, $this->remaining)->delay(now()->addSeconds(30));
                    $app = null; // still deploying: keep it

                    return;
                }

                $run->finish('failed', sprintf("The deploy didn't finish within %d minutes.", intdiv($run->template->ready_timeout + self::GRACE_SECONDS, 60)));
            } elseif ($deployment->status !== DeploymentStatus::Completed) {
                $run->finish('failed', $deployment->failure_reason ?? 'The deploy failed.');
            } else {
                $code = $this->probe($ssh, $app, $run);
                $code >= 200 && $code < 400
                    ? $run->finish('passed')
                    : $run->finish('failed', "The sign-in page answered {$code}.");
            }
        } catch (Throwable $e) {
            $run->finish('failed', "The check stopped: {$e->getMessage()}");
        } finally {
            // Nothing here may throw, or the batch would stop without a report.
            if ($app !== null) {
                rescue(fn () => $delete->handle($app, Team::query()->findOrFail($app->team_id)->owner), report: true);
                rescue(fn () => $run->forceFill(['application_id' => null])->save(), report: true);
            }

            if ($run->status !== 'running') {
                rescue(fn () => StartTemplateSmokeTest::next($run->batch, $this->remaining), report: true);
            }
        }
    }

    private function probe(SshService $ssh, Application $app, TemplateSmokeRun $run): int
    {
        $path = $run->template->admin_login['login_path'] ?? $run->template->ready_path;
        $path = str_starts_with($path, '/') ? $path : '/'.$path;
        $url = Shell::quote("http://127.0.0.1:{$app->port_blue}{$path}");

        $result = $ssh->execute($app->server, "curl -s -o /dev/null -m 20 -w '%{http_code}' {$url}", timeout: 40);

        return (int) trim($result->output);
    }
}
