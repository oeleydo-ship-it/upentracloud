<?php

declare(strict_types=1);

namespace App\Domains\Scheduling\Actions;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Scheduling\Models\CronJob;
use App\Domains\Scheduling\Services\CronSchedule;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Services\PhpVersionManager;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/** Stores a cron job, then pushes the crontab. A failed push keeps the job and marks the server out of sync. */
final class SaveCronJob
{
    public function __construct(
        private readonly SyncCrontab $sync,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{expression?: string|null, command?: string|null, description?: string|null, scheduler_for?: string|null}  $data
     * @return array{CronJob, bool} the job and whether the server was updated
     *
     * @throws ValidationException
     */
    public function handle(Server $server, array $data, ?CronJob $job = null, ?User $by = null): array
    {
        $attributes = isset($data['scheduler_for'])
            ? self::scheduler($server, $data['scheduler_for'])
            : self::custom($data);

        $job ??= new CronJob(['team_id' => $server->team_id, 'server_id' => $server->id]);
        $action = $job->exists ? 'cron_job.updated' : 'cron_job.created';
        $job->fill($attributes)->save();
        $this->audit->record($action, $job, ['expression' => $job->expression, 'command' => $job->command]);

        return [$job, $this->sync->handle($server, $by)];
    }

    /**
     * @param  array{expression?: string|null, command?: string|null, description?: string|null}  $data
     * @return array{expression: string, command: string, description: string|null, application_id: null}
     *
     * @throws ValidationException
     */
    private static function custom(array $data): array
    {
        $expression = preg_replace('/ +/', ' ', trim((string) ($data['expression'] ?? ''), ' ')) ?? '';
        CronSchedule::validate($expression);

        $command = (string) ($data['command'] ?? '');
        if ($command === '' || mb_strlen($command) > 1000 || preg_match('/[\r\n\0]/', $command) === 1) {
            throw ValidationException::withMessages(['command' => 'Enter a command of up to 1000 characters on one line.']);
        }

        $description = $data['description'] ?? null;

        return [
            'expression' => $expression,
            'command' => $command,
            'description' => $description === null || $description === '' ? null : mb_substr(preg_replace('/[\r\n]+/', ' ', $description) ?? '', 0, 200),
            'application_id' => null,
        ];
    }

    /**
     * @return array{expression: string, command: string, description: string, application_id: int}
     *
     * @throws ValidationException
     */
    private static function scheduler(Server $server, string $appUlid): array
    {
        $app = Application::withoutTeamScope()->where('server_id', $server->id)->where('ulid', $appUlid)->first();

        if ($app === null || $app->type !== AppType::Laravel) {
            throw ValidationException::withMessages(['scheduler_for' => 'Choose a Laravel app on this server.']);
        }

        // A second schedule:run would run every scheduled task in the app twice.
        if (CronJob::withoutTeamScope()->where('application_id', $app->id)->exists()) {
            throw ValidationException::withMessages(['scheduler_for' => "{$app->name} already has the Laravel scheduler."]);
        }

        $phpBin = PhpVersionManager::binaryFor($app->phpVersion());

        return [
            'expression' => '* * * * *',
            'command' => "cd /home/upentra/apps/{$app->slug}/current && {$phpBin} artisan schedule:run >> /dev/null 2>&1",
            'description' => "Laravel scheduler for {$app->name}",
            'application_id' => $app->id,
        ];
    }
}
