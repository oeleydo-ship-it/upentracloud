<?php

declare(strict_types=1);

namespace App\Domains\Applications\Console;

use App\Domains\Applications\Jobs\RemoveAppFromServer;
use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Teams\Models\Team;
use Illuminate\Console\Command;
use Throwable;

/**
 * Cleans what deleted apps left on a server. Without a slug it only lists the folders under
 * /home/upentra/apps that no live app owns. With one, it removes that folder and the app's
 * nginx site, processes and containers; if Upentra still holds the deleted app (its clean-up
 * failed), the normal clean-up runs instead, which also drops the databases Upentra created
 * for it. Databases of apps Upentra no longer knows are never dropped: whose they are can't
 * be told any more.
 */
final class RemoveAppLeftovers extends Command
{
    protected $signature = 'apps:remove-leftovers
        {server : The server\'s ULID or name}
        {slug? : The deleted app\'s folder name under /home/upentra/apps; omit to list leftovers}
        {--force : Do not ask for confirmation}';

    protected $description = 'List or remove the files deleted apps left on a server';

    public function handle(SshService $ssh, ScriptRenderer $scripts, AuditLogger $audit): int
    {
        $server = $this->server((string) $this->argument('server'));
        if ($server === null) {
            return self::FAILURE;
        }

        $slug = $this->argument('slug');

        return $slug === null ? $this->list($server, $ssh) : $this->remove($server, (string) $slug, $ssh, $scripts, $audit);
    }

    private function list(Server $server, SshService $ssh): int
    {
        try {
            $result = $ssh->execute($server, 'ls -1 '.Application::BASE_PATH.' 2>/dev/null || true', timeout: 60);
        } catch (Throwable $e) {
            $this->error("Couldn't reach {$server->name}: {$e->getMessage()}");

            return self::FAILURE;
        }

        $live = Application::withoutTeamScope()->where('server_id', $server->id)->pluck('slug')->all();
        $trashed = Application::withoutTeamScope()->onlyTrashed()->where('server_id', $server->id)->pluck('slug')->all();
        $rows = [];
        foreach (preg_split('/\R/', trim($result->output)) ?: [] as $folder) {
            if ($folder !== '' && ! in_array($folder, $live, true)) {
                $rows[] = [Application::BASE_PATH."/{$folder}", in_array($folder, $trashed, true) ? 'deleted app, clean-up unfinished' : 'no app in Upentra'];
            }
        }

        if ($rows === []) {
            $this->info("No leftover app folders on {$server->name}.");

            return self::SUCCESS;
        }

        $this->table(['Folder', 'State'], $rows);
        $this->line("Remove one with: php artisan apps:remove-leftovers {$server->ulid} <folder>");

        return self::SUCCESS;
    }

    private function remove(Server $server, string $slug, SshService $ssh, ScriptRenderer $scripts, AuditLogger $audit): int
    {
        if (preg_match('/^[a-z0-9][a-z0-9-]*$/', $slug) !== 1 || strlen($slug) > 60) {
            $this->error("{$slug} is not an app folder name.");

            return self::FAILURE;
        }

        if (Application::withoutTeamScope()->where('server_id', $server->id)->where('slug', $slug)->exists()) {
            $this->error("{$slug} belongs to a live app on {$server->name}. Delete the app in App Platform instead.");

            return self::FAILURE;
        }

        $path = Application::BASE_PATH."/{$slug}";
        $deleted = Application::withoutTeamScope()->onlyTrashed()->where('server_id', $server->id)->where('slug', $slug)->first();
        $what = $deleted === null
            ? "{$path}, its nginx site, processes and containers"
            : "{$path}, its nginx site, processes, containers and the databases Upentra created for {$deleted->name}";

        if (! $this->option('force') && ! $this->confirm("Permanently remove {$what} on {$server->name}?")) {
            $this->line('Nothing removed.');

            return self::SUCCESS;
        }

        if ($deleted !== null) {
            $deleted->forceFill(['removal_error' => null, 'removal_failed_at' => null])->save();
            try {
                // Run here, not queued: the result is reported below.
                app()->call([new RemoveAppFromServer(
                    $deleted->id, $deleted->server_id, $deleted->slug, $deleted->path(), array_values($deleted->removal_certificates ?? []),
                    $deleted->isTemplate() ? $deleted->composeProject() : null,
                ), 'handle']);
            } catch (Throwable $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            if (Application::withoutTeamScope()->withTrashed()->whereKey($deleted->id)->exists()) {
                $this->warn("{$deleted->name} is still being removed (a deploy holds its lock); the queue will finish it.");

                return self::SUCCESS;
            }

            $this->info("Removed {$path} and {$deleted->name}'s databases from {$server->name}.");

            return self::SUCCESS;
        }

        try {
            $result = $ssh->runScript($server, $scripts->render('deploy.remove-app', [
                'slug' => $slug, 'appPath' => $path, 'certificates' => [], 'project' => "{$slug}-app",
            ]), timeout: 300);
        } catch (Throwable $e) {
            $this->error("Couldn't reach {$server->name}: {$e->getMessage()}");

            return self::FAILURE;
        }

        if (! $result->successful()) {
            $this->error(RemoveAppFromServer::scriptFailure($result->output, $result->exitCode, $result->timedOut));

            return self::FAILURE;
        }

        $audit->record('app.leftovers_removed', $server, ['path' => $path], Team::query()->find($server->team_id));
        $this->info("Removed {$path} from {$server->name}.");

        return self::SUCCESS;
    }

    private function server(string $key): ?Server
    {
        $servers = Server::withoutTeamScope()->where('ulid', $key)->get();
        if ($servers->isEmpty()) {
            $servers = Server::withoutTeamScope()->where('name', $key)->get();
        }

        if ($servers->count() !== 1) {
            $this->error($servers->isEmpty() ? "No server matches {$key}." : "More than one server is called {$key}. Use its ULID.");

            return null;
        }

        return $servers->sole();
    }
}
