<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Jobs;

use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Ssh\Exceptions\SshException;
use App\Domains\Teams\Models\Team;
use App\Domains\WordPressSecurity\Cli\WpCli;
use App\Domains\WordPressSecurity\Cli\WpCliCommand;
use App\Domains\WordPressSecurity\Enums\ActionStatus;
use App\Domains\WordPressSecurity\Models\WpSecurityAction;
use App\Domains\WordPressSecurity\Models\WpSecurityState;
use App\Domains\WordPressSecurity\Plugins\SecurityPluginCatalog;
use App\Domains\WordPressSecurity\Services\Inventory;
use App\Domains\WordPressSecurity\Services\WordPressReadiness;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Throwable;

/**
 * Carries out one plugin or theme change with WP-CLI, then reads the plugin list again and
 * reports what WordPress says, not what was asked for. Every outcome is audited.
 */
final class RunPluginAction implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    // Readiness (90 s) + plugin list (120 s) + the change (240 s), with room to spare.
    public int $timeout = 480;

    public int $tries = 1;

    public function __construct(public readonly int $actionId, public readonly bool $confirmConflicts = false)
    {
        $this->onConnection((string) config('queue.long_connection'));
        $this->onQueue('ssh');
    }

    public function handle(WpCli $cli, WordPressReadiness $readiness, SecurityPluginCatalog $catalog, AuditLogger $audit): void
    {
        $action = WpSecurityAction::withoutTeamScope()->find($this->actionId);
        if ($action === null || $action->status !== ActionStatus::Queued) {
            return;
        }

        $app = Application::withoutGlobalScopes()->whereNull('deleted_at')->find($action->application_id);
        if ($app === null) {
            $this->finish($action, ActionStatus::Failed, 'The app was deleted.');

            return;
        }

        $claimed = WpSecurityAction::withoutTeamScope()->whereKey($action->id)->where('status', ActionStatus::Queued->value)
            ->update(['status' => ActionStatus::Running->value]);
        if ($claimed === 0) {
            return;
        }
        $action->refresh();
        [$type, $verb] = explode('_', $action->kind, 2);
        $slug = (string) $action->target;
        $name = $catalog->find($slug)['name'] ?? $this->installedName($app, $type, $slug) ?? $slug;

        try {
            [$status, $message] = $this->perform($cli, $readiness, $catalog, $app, $type, $verb, $slug, $name);
        } catch (SshException) {
            [$status, $message] = [ActionStatus::Failed, "Upentra couldn't connect to {$app->server->name}."];
        }

        $this->finish($action, $status, $message);

        $team = Team::query()->find($app->team_id);
        $audit->record("wordpress.{$action->kind}", $app, [$type => $slug, 'result' => $status->value], $team);
    }

    public function failed(Throwable $e): void
    {
        $action = WpSecurityAction::withoutTeamScope()->find($this->actionId);
        if ($action !== null && $action->status->isActive()) {
            $this->finish($action, ActionStatus::Failed, 'The change stopped unexpectedly. Check the plugin list before trying again.');
        }
    }

    /** @return array{0: ActionStatus, 1: string} */
    private function perform(WpCli $cli, WordPressReadiness $readiness, SecurityPluginCatalog $catalog, Application $app, string $type, string $verb, string $slug, string $name): array
    {
        $ready = $readiness->check($app, fresh: true);
        if ($ready['state'] !== WordPressReadiness::READY) {
            return [ActionStatus::Failed, $ready['message']];
        }

        $list = $type === 'theme' ? WpCliCommand::themeList() : WpCliCommand::pluginList();
        $current = $cli->run($app, [$list]);
        if (! $current->running) {
            return [ActionStatus::Failed, "WordPress isn't running, so nothing was changed."];
        }
        if (! $current->ok(0) || ! is_array($current->json(0))) {
            $said = Str::limit(trim((string) ($current->at(0)['output'] ?? '')), 300);

            return [ActionStatus::Failed, "WP-CLI couldn't list the {$type}s, so nothing was changed. It said: {$said}"];
        }
        $before = $this->find($current->json(0), $slug);

        // The stored list can be stale (changes made in wp-admin): check overlaps against now.
        if ($verb === 'activate' && ! $this->confirmConflicts) {
            $active = collect(Inventory::components($current->json(0)))->where('status', 'active')->pluck('slug')->all();
            $conflicts = $catalog->conflicts($slug, $active);
            if ($conflicts !== []) {
                $names = collect($conflicts)->map(fn (string $s) => $catalog->find($s)['name'] ?? $s)->join(', ', ' and ');

                return [ActionStatus::Failed, "{$name} wasn't activated: {$names} is active on the site and overlaps with it. Confirm to activate it anyway."];
            }
        }

        if ($verb === 'install' && $before !== null) {
            return [ActionStatus::Succeeded, "{$name} is already installed."];
        }
        if ($verb !== 'install' && $before === null) {
            return [ActionStatus::Failed, "{$name} isn't installed."];
        }

        $command = match ("{$type}_{$verb}") {
            'plugin_install' => WpCliCommand::pluginInstall($slug),
            'plugin_activate' => WpCliCommand::pluginActivate($slug),
            'plugin_deactivate' => WpCliCommand::pluginDeactivate($slug),
            'plugin_update' => WpCliCommand::pluginUpdate($slug),
            'theme_update' => WpCliCommand::themeUpdate($slug),
        };

        $result = $cli->run($app, [$command, $list], timeout: 240);
        $rows = $result->json(1);
        $this->remember($app, $type, $rows);
        $after = $this->find($rows, $slug);

        if (! $result->ok(0)) {
            $said = Str::limit(trim((string) ($result->at(0)['output'] ?? '')), 300);

            return [ActionStatus::Failed, $said !== '' ? "WP-CLI said: {$said}" : "WP-CLI couldn't {$verb} {$name}."];
        }

        return match ($verb) {
            'install' => $after !== null
                ? [ActionStatus::Succeeded, "{$name} is installed. Activate it when you are ready."]
                : [ActionStatus::Failed, "WordPress didn't report {$name} as installed after the install."],
            'activate' => ($after['status'] ?? null) === 'active'
                ? [ActionStatus::Succeeded, "{$name} is active."]
                : [ActionStatus::Failed, "WordPress didn't report {$name} as active."],
            'deactivate' => $after !== null && $after['status'] !== 'active'
                ? [ActionStatus::Succeeded, "{$name} is deactivated."]
                : [ActionStatus::Failed, "WordPress still reports {$name} as active."],
            default => $after !== null
                ? [ActionStatus::Succeeded, "{$name} is at version {$after['version']}."]
                : [ActionStatus::Failed, "WordPress didn't list {$name} after the update."],
        };
    }

    /** @return array{slug: string, name: string, status: string, version: string, update_version: string|null}|null */
    private function find(mixed $rows, string $slug): ?array
    {
        return collect(Inventory::components($rows))->firstWhere('slug', $slug);
    }

    /** Keeps the stored list in step with what WordPress just reported. */
    private function remember(Application $app, string $type, mixed $rows): void
    {
        if (is_array($rows)) {
            WpSecurityState::for($app)->forceFill([$type === 'theme' ? 'themes' : 'plugins' => Inventory::components($rows), 'inventory_at' => Date::now()])->save();
        }
    }

    private function installedName(Application $app, string $type, string $slug): ?string
    {
        $items = WpSecurityState::for($app)->{$type === 'theme' ? 'themes' : 'plugins'} ?? [];

        return collect($items)->firstWhere('slug', $slug)['name'] ?? null;
    }

    private function finish(WpSecurityAction $action, ActionStatus $status, string $message): void
    {
        $action->forceFill(['status' => $status, 'message' => mb_substr($message, 0, 500), 'finished_at' => Date::now()])->save();
    }
}
