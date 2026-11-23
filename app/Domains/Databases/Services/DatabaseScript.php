<?php

declare(strict_types=1);

namespace App\Domains\Databases\Services;

use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Provisioning\TaskRunner;
use App\Domains\Servers\Enums\ServerTaskStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Exceptions\SshException;
use App\Models\User;

/**
 * Runs SQL on a server as a task in its activity log. The statements travel
 * base64-encoded inside the uploaded script and are piped to the client, so they
 * (and any password in them) never appear on a command line or in output.
 */
final class DatabaseScript
{
    public function __construct(
        private readonly TaskRunner $tasks,
        private readonly ScriptRenderer $scripts,
    ) {}

    /**
     * @param  list<string>  $statements
     * @return bool whether the server applied every statement
     */
    public function mysql(Server $server, string $taskName, array $statements, ?User $by = null): bool
    {
        return $this->run($server, $taskName, $this->scripts->render('databases.mysql', [
            'sql' => base64_encode(implode("\n", $statements)."\n"),
        ]), $by);
    }

    private function run(Server $server, string $taskName, string $script, ?User $by): bool
    {
        try {
            return $this->tasks->run($server, $taskName, $script, $by, timeout: 120)->status === ServerTaskStatus::Finished;
        } catch (SshException $e) {
            report($e);

            return false;
        }
    }
}
