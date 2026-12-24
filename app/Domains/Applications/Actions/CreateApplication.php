<?php

declare(strict_types=1);

namespace App\Domains\Applications\Actions;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Services\PortAllocator;
use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Billing\Services\PlanLimitGuard;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\KeyGenerator;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Creates an app on one of the team's ready servers with its own deploy key,
 * webhook secret, production environment and (for proxied types) blue/green ports.
 * Authorization: ApplicationPolicy::create. Input shape: StoreAppRequest.
 */
final class CreateApplication
{
    /** @var list<callable(Application, User): void> run after the app exists (GitHub hooks, platform domain) */
    private array $afterCreate = [];

    public function __construct(
        private readonly PortAllocator $ports,
        private readonly KeyGenerator $keys,
        private readonly AuditLogger $audit,
    ) {}

    /** @param  callable(Application, User): void  $callback */
    public function afterCreate(callable $callback): void
    {
        $this->afterCreate[] = $callback;
    }

    /**
     * @param  array{name: string, server: string, type: string, repository_url: string|null, repository_full_name?: string|null, branch: string, database?: string|null, source?: 'git'|'template', health_check_path?: string}  $input
     *
     * @throws ValidationException
     */
    public function handle(Team $team, User $by, array $input): Application
    {
        $server = Server::withoutTeamScope()
            ->where('team_id', $team->id)
            ->where('ulid', $input['server'])
            ->where('status', ServerStatus::Ready)
            ->first() ?? throw ValidationException::withMessages(['server' => 'Choose one of your ready servers.']);

        $type = AppType::from($input['type']);

        return DB::transaction(function () use ($team, $by, $input, $server, $type): Application {
            app(PlanLimitGuard::class)->ensure($team, 'apps');
            [$blue, $green] = $type->needsPorts() ? $this->ports->allocate($server) : [null, null];
            $pair = $this->keys->ed25519("upentra deploy {$input['name']}");

            $app = new Application([
                'team_id' => $team->id,
                'server_id' => $server->id,
                'name' => $input['name'],
                'slug' => $this->uniqueSlug($server, $input['name']),
                'type' => $type,
                'php_version' => isset($input['php_version']) && is_string($input['php_version']) && trim($input['php_version']) !== ''
                    ? trim($input['php_version'])
                    : null,
                'php_memory_limit' => isset($input['php_memory_limit']) && is_string($input['php_memory_limit']) && trim($input['php_memory_limit']) !== ''
                    ? trim($input['php_memory_limit'])
                    : null,
                'source' => $input['source'] ?? 'git',
                'repository_url' => $input['repository_url'],
                'repository_provider' => match (true) {
                    ($input['source'] ?? 'git') === 'template' => 'template',
                    ($input['repository_full_name'] ?? null) !== null => 'github',
                    default => 'git',
                },
                'repository_full_name' => $input['repository_full_name'] ?? null,
                'branch' => $input['branch'],
                // Pushes don't deploy until the team turns Automatic on in Settings.
                'auto_deploy' => false,
                'health_check_path' => $input['health_check_path'] ?? '/',
                'port_blue' => $blue,
                'port_green' => $green,
            ]);
            $app->forceFill([
                'database_choice' => $input['database'] ?? null,
                'webhook_secret' => Str::random(40),
                'deploy_key_public' => $pair['public'],
                'deploy_key_private' => $pair['private'],
            ])->save();

            $app->production();

            foreach ($this->afterCreate as $callback) {
                $callback($app, $by);
            }

            $this->audit->record('app.created', $app, ['name' => $app->name, 'server' => $server->name], $team);

            return $app;
        });
    }

    private function uniqueSlug(Server $server, string $name): string
    {
        $base = Str::slug($name);
        $slug = $base;

        // Deleted apps count too: their clean-up on the server may not have finished.
        for ($i = 2; Application::withoutTeamScope()->withTrashed()->where('server_id', $server->id)->where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }
}
