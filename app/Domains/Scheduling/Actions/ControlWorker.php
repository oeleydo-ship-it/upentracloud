<?php

declare(strict_types=1);

namespace App\Domains\Scheduling\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Provisioning\TaskRunner;
use App\Domains\Scheduling\Models\Worker;
use App\Domains\Servers\Enums\ServerTaskStatus;
use App\Domains\Ssh\Exceptions\SshException;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class ControlWorker
{
    public const ACTIONS = ['start', 'stop', 'restart'];

    public function __construct(
        private readonly TaskRunner $tasks,
        private readonly ScriptRenderer $scripts,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws ValidationException */
    public function handle(Worker $worker, string $action, ?User $by = null): void
    {
        if (! in_array($action, self::ACTIONS, true)) {
            throw new InvalidArgumentException("Unknown worker action {$action}.");
        }

        $script = $this->scripts->render('scheduling.control-worker', ['action' => $action, 'program' => $worker->programName()]);

        try {
            $ok = $this->tasks->run($worker->server, ucfirst($action)." worker {$worker->id}", $script, $by, 120)->status === ServerTaskStatus::Finished;
        } catch (SshException $e) {
            report($e);
            $ok = false;
        }

        if (! $ok) {
            throw ValidationException::withMessages(['worker' => "Couldn't {$action} the worker. See the activity log for details."]);
        }

        $this->audit->record("worker.{$action}", $worker, ['command' => $worker->command]);
    }
}
