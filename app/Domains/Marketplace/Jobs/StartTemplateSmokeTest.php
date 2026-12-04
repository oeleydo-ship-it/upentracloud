<?php

declare(strict_types=1);

namespace App\Domains\Marketplace\Jobs;

use App\Domains\Marketplace\Actions\InstallTemplate;
use App\Domains\Marketplace\Models\Template;
use App\Domains\Marketplace\Models\TemplateSmokeRun;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Installs the first template of the list on the smoke server as `smoke-{slug}`, then hands
 * over to FinishTemplateSmokeTest. Templates are tested one at a time, so the server only
 * ever runs one of them.
 */
final class StartTemplateSmokeTest implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 300;

    /** @param  list<int>  $templateIds */
    public function __construct(public readonly string $batch, public readonly array $templateIds)
    {
        // Installing can outlast the default connection's retry_after.
        $this->onConnection((string) config('queue.long_connection'));
    }

    /** The worker gave up on this job (killed, timed out): fail its run and go on. */
    public function failed(?Throwable $e): void
    {
        $id = $this->templateIds[0] ?? null;

        if ($id === null) {
            return;
        }

        $run = TemplateSmokeRun::query()->where('batch', $this->batch)->where('template_id', $id)->where('status', 'running')->latest('id')->first()
            ?? TemplateSmokeRun::query()->create(['batch' => $this->batch, 'template_id' => $id, 'status' => 'running', 'started_at' => now()]);

        FinishTemplateSmokeTest::abandon($run, 'The install stopped: '.($e?->getMessage() ?? 'the job was stopped.'));
        self::next($this->batch, array_slice($this->templateIds, 1));
    }

    public function handle(InstallTemplate $install): void
    {
        $remaining = $this->templateIds;
        $template = null;

        while ($template === null && $remaining !== []) {
            $template = Template::query()->find(array_shift($remaining));
        }

        if ($template === null) {
            TemplateSmokeRun::reportBatch($this->batch);

            return;
        }

        $run = TemplateSmokeRun::query()->create([
            'batch' => $this->batch, 'template_id' => $template->id, 'status' => 'running', 'started_at' => now(),
        ]);

        $server = Server::withoutTeamScope()->where('ulid', (string) config('marketplace.smoke_server'))->first();

        if ($server === null || $server->status !== ServerStatus::Ready) {
            // Nothing else can install either: end the batch here.
            $run->finish('failed', "The smoke server isn't ready.");
            TemplateSmokeRun::reportBatch($this->batch);

            return;
        }

        $team = Team::query()->findOrFail($server->team_id);

        try {
            $app = $install->handle($team, $team->owner, $template, [
                'server' => $server->ulid,
                'name' => "smoke-{$template->slug}",
                'values' => self::values($template),
            ]);
        } catch (Throwable $e) {
            $run->finish('failed', $e instanceof ValidationException
                ? (string) collect($e->errors())->flatten()->first()
                : "Couldn't install: {$e->getMessage()}");
            self::next($this->batch, $remaining);

            return;
        }

        $run->forceFill(['application_id' => $app->id])->save();
        FinishTemplateSmokeTest::dispatch($run->id, $remaining)->delay(now()->addSeconds(30));
    }

    /**
     * Starts the next template, or reports the batch when none are left.
     *
     * @param  array<int, int>  $remaining
     */
    public static function next(string $batch, array $remaining): void
    {
        if ($remaining === []) {
            TemplateSmokeRun::reportBatch($batch);

            return;
        }

        self::dispatch($batch, array_values($remaining));
    }

    /**
     * What a customer would type: an email address for email fields and a plain word for
     * other required fields without a default. Defaults and generated secrets are filled in
     * by the installer.
     *
     * @return array<string, string>
     */
    public static function values(Template $template): array
    {
        $values = [];

        foreach ($template->environment_variables as $variable) {
            if ($variable['generate'] !== 'none' || ($variable['default'] ?? '') !== '') {
                continue;
            }

            if (str_contains($variable['key'], 'EMAIL')) {
                $values[$variable['key']] = 'smoke@upentra.invalid';
            } elseif ($variable['required']) {
                $values[$variable['key']] = 'smoketest';
            }
        }

        return $values;
    }
}
