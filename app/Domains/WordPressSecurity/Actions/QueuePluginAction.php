<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Actions;

use App\Domains\Applications\Models\Application;
use App\Domains\WordPressSecurity\Cli\WpCliCommand;
use App\Domains\WordPressSecurity\Enums\ActionStatus;
use App\Domains\WordPressSecurity\Exceptions\PluginConflict;
use App\Domains\WordPressSecurity\Exceptions\ScanAlreadyRunning;
use App\Domains\WordPressSecurity\Jobs\RunPluginAction;
use App\Domains\WordPressSecurity\Models\WpSecurityAction;
use App\Domains\WordPressSecurity\Models\WpSecurityState;
use App\Domains\WordPressSecurity\Plugins\SecurityPluginCatalog;
use App\Domains\WordPressSecurity\Services\SecurityLock;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Queues a plugin or theme change. Catalog plugins can be installed, activated, deactivated
 * and updated; any plugin or theme the site really has can be updated (to fix a finding).
 * Nothing else reaches the server.
 */
final class QueuePluginAction
{
    public const ACTIONS = ['install', 'activate', 'deactivate', 'update'];

    public function __construct(
        private readonly SecurityPluginCatalog $catalog,
        private readonly SecurityLock $lock,
    ) {}

    /**
     * @throws ValidationException|PluginConflict|ScanAlreadyRunning
     */
    public function handle(Application $app, User $by, string $slug, string $action, bool $confirmConflicts = false): WpSecurityAction
    {
        $plugin = $this->catalog->find($slug);
        if ($plugin === null) {
            throw ValidationException::withMessages(['plugin' => 'Upentra only manages the listed security plugins.']);
        }
        if (! in_array($action, self::ACTIONS, true)) {
            throw ValidationException::withMessages(['action' => 'Choose install, activate, deactivate or update.']);
        }

        if ($action === 'activate' && ! $confirmConflicts) {
            $active = collect(WpSecurityState::for($app)->plugins ?? [])->where('status', 'active')->pluck('slug')->all();
            $conflicts = $this->catalog->conflicts($slug, $active);

            if ($conflicts !== []) {
                $names = collect($conflicts)->map(fn (string $s) => $this->catalog->find($s)['name'] ?? $s)->join(', ', ' and ');
                $overlap = collect($plugin['groups'])->map(fn (string $g) => SecurityPluginCatalog::GROUP_LABELS[$g] ?? $g)->join(', ', ' and ');

                throw new PluginConflict($conflicts, "{$plugin['name']} overlaps with {$names} ({$overlap}). Running both can lock people out or break the site. Confirm to activate it anyway.");
            }
        }

        return $this->queue($app, $by, "plugin_{$action}", $slug, $confirmConflicts);
    }

    /**
     * Updates an installed plugin or theme to fix a finding.
     *
     * @param  'plugin'|'theme'  $type
     *
     * @throws ValidationException|ScanAlreadyRunning
     */
    public function update(Application $app, User $by, string $type, string $slug): WpSecurityAction
    {
        $installed = collect(WpSecurityState::for($app)->{$type === 'theme' ? 'themes' : 'plugins'} ?? [])->pluck('slug')->all();

        if (! WpCliCommand::validSlug($slug) || ! in_array($slug, $installed, true)) {
            throw ValidationException::withMessages(['component' => "This {$type} isn't installed on the site. Run a scan to refresh the list."]);
        }

        return $this->queue($app, $by, "{$type}_update", $slug);
    }

    private function queue(Application $app, User $by, string $kind, string $slug, bool $confirmConflicts = false): WpSecurityAction
    {
        $record = $this->lock->claim($app, fn () => WpSecurityAction::withoutTeamScope()->create([
            'team_id' => $app->team_id,
            'application_id' => $app->id,
            'user_id' => $by->id,
            'kind' => $kind,
            'target' => $slug,
            'status' => ActionStatus::Queued,
        ]));

        RunPluginAction::dispatch($record->id, $confirmConflicts);

        return $record;
    }
}
