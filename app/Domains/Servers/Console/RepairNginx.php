<?php

declare(strict_types=1);

namespace App\Domains\Servers\Console;

use App\Domains\Applications\Models\Application;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Contracts\SshService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Repairs a server whose nginx no longer passes `nginx -t`: removes the sites of apps that
 * are no longer on it (deleted apps whose clean-up didn't finish) and points any site whose
 * certificate is gone at a placeholder, then reloads nginx. Safe to re-run.
 */
final class RepairNginx extends Command
{
    protected $signature = 'servers:repair-nginx {server : The server\'s ULID or name}';

    protected $description = "Remove deleted apps' nginx sites and fix sites whose certificate is gone";

    public function handle(SshService $ssh, ScriptRenderer $scripts): int
    {
        $key = (string) $this->argument('server');
        $servers = Server::withoutTeamScope()->where('ulid', $key)->get();

        if ($servers->isEmpty()) {
            $servers = Server::withoutTeamScope()->where('name', $key)->get();
        }

        if ($servers->count() !== 1) {
            $this->error($servers->isEmpty() ? "No server matches {$key}." : "More than one server is called {$key}. Use its ULID.");

            return self::FAILURE;
        }

        $server = $servers->sole();
        // Every app still on the server, deployed or not; soft-deleted ones are what's removed.
        /** @var list<string> $slugs */
        $slugs = array_values(Application::withoutTeamScope()->where('server_id', $server->id)->pluck('slug')->all());

        try {
            $result = $ssh->runScript($server, $scripts->render('deploy.repair-nginx', ['slugs' => $slugs]), timeout: 120);
        } catch (Throwable $e) {
            $this->error("Couldn't reach {$server->name}: {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->line(trim($result->output));

        return $result->successful() ? self::SUCCESS : self::FAILURE;
    }
}
