<?php

declare(strict_types=1);

namespace App\Domains\Databases\Services;

use App\Domains\Databases\Enums\DatabaseEngine;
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
 *
 * @phpstan-import-type Chunk from DatabaseSql
 */
final class DatabaseScript
{
    public function __construct(
        private readonly TaskRunner $tasks,
        private readonly ScriptRenderer $scripts,
    ) {}

    /**
     * @param  list<Chunk>  $chunks
     * @return bool whether the server applied every statement
     */
    public function run(Server $server, DatabaseEngine $engine, string $taskName, array $chunks, ?User $by = null): bool
    {
        $script = match ($engine) {
            // MySQL statements name their database, so they all go through one client.
            DatabaseEngine::MySql => $this->scripts->render('databases.mysql', [
                'sql' => base64_encode(implode("\n", array_column($chunks, 'sql'))."\n"),
            ]),
            DatabaseEngine::PostgreSql => $this->scripts->render('databases.postgres', [
                'chunks' => array_map(fn (array $chunk) => [
                    'database' => $chunk['database'],
                    'sql' => base64_encode($chunk['sql']."\n"),
                ], $chunks),
            ]),
        };

        return $this->runScript($server, $taskName, $script, $by, 120);
    }

    public function installPostgres(Server $server, ?User $by = null): bool
    {
        return $this->runScript($server, 'Install PostgreSQL', $this->scripts->render('databases.install-postgres'), $by, 900);
    }

    private function runScript(Server $server, string $taskName, string $script, ?User $by, int $timeout): bool
    {
        try {
            return $this->tasks->run($server, $taskName, $script, $by, $timeout)->status === ServerTaskStatus::Finished;
        } catch (SshException $e) {
            report($e);

            return false;
        }
    }
}
