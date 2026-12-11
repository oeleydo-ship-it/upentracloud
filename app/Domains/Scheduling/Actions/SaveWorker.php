<?php

declare(strict_types=1);

namespace App\Domains\Scheduling\Actions;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Scheduling\Models\Worker;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Services\PhpVersionManager;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/** Stores a worker, then pushes Supervisor's config. A failed push keeps the worker and marks the server out of sync. */
final class SaveWorker
{
    public const LARAVEL_QUEUE = 'php artisan queue:work --sleep=3 --tries=3 --max-time=3600';

    public function __construct(
        private readonly SyncWorkers $sync,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{command?: string|null, processes: int, application?: string|null, queue_for?: string|null}  $data
     * @return array{Worker, bool} the worker and whether the server was updated
     *
     * @throws ValidationException
     */
    public function handle(Server $server, array $data, ?Worker $worker = null, ?User $by = null): array
    {
        if (isset($data['queue_for'])) {
            $app = self::app($server, $data['queue_for'], 'queue_for');

            if ($app->type !== AppType::Laravel) {
                throw ValidationException::withMessages(['queue_for' => 'Choose a Laravel app on this server.']);
            }

            $command = self::laravelQueueCommand($app);
        } else {
            $app = isset($data['application']) ? self::app($server, $data['application'], 'application') : null;
            $command = self::command((string) ($data['command'] ?? ''));
            if ($app !== null && $app->type === AppType::Laravel) {
                $command = self::bindPhpBinary($command, $app);
            }
        }

        $worker ??= new Worker(['team_id' => $server->team_id, 'server_id' => $server->id]);
        $action = $worker->exists ? 'worker.updated' : 'worker.created';
        $worker->fill([
            'application_id' => $app?->id,
            'command' => $command,
            'directory' => $app === null ? '/home/upentra' : "/home/upentra/apps/{$app->slug}/current",
            'processes' => $data['processes'],
        ])->save();
        $this->audit->record($action, $worker, ['command' => $command, 'processes' => $worker->processes]);

        return [$worker, $this->sync->handle($server, $by)];
    }

    public static function laravelQueueCommand(Application $app): string
    {
        return PhpVersionManager::binaryFor($app->phpVersion()).' artisan queue:work --sleep=3 --tries=3 --max-time=3600';
    }

    public static function bindPhpBinary(string $command, Application $app): string
    {
        $bin = PhpVersionManager::binaryFor($app->phpVersion());

        return preg_replace('/^(?:\/usr\/bin\/)?php(?:8\.\d)?\s+artisan\b/', "{$bin} artisan", $command) ?? $command;
    }

    /** @throws ValidationException */
    private static function command(string $command): string
    {
        if ($command === '' || mb_strlen($command) > 1000 || preg_match('/[\r\n\0]/', $command) === 1) {
            throw ValidationException::withMessages(['command' => 'Enter a command of up to 1000 characters on one line.']);
        }

        // Supervisor reads a space followed by ";" as the start of a comment and has no escape for it.
        if (preg_match('/\s;/', $command) === 1) {
            throw ValidationException::withMessages(['command' => 'Supervisor reads " ;" as a comment. Put the command in a script and run that instead.']);
        }

        return $command;
    }

    /** @throws ValidationException */
    private static function app(Server $server, string $ulid, string $field): Application
    {
        $app = Application::withoutTeamScope()->where('server_id', $server->id)->where('ulid', $ulid)->first();

        if ($app === null) {
            throw ValidationException::withMessages([$field => $field === 'queue_for' ? 'Choose a Laravel app on this server.' : 'Choose an app on this server.']);
        }

        return $app;
    }
}
