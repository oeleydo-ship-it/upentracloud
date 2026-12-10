<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Services;

use App\Domains\Applications\Models\Application;
use App\Domains\Ssh\Exceptions\SshException;
use App\Domains\WordPressSecurity\Cli\WpCli;
use App\Domains\WordPressSecurity\Cli\WpCliCommand;
use App\Domains\WordPressSecurity\Exceptions\InventoryFailed;
use App\Domains\WordPressSecurity\Models\WpSecurityState;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

/**
 * Reads what is really installed (WordPress core, plugins, themes and available updates)
 * from the running site with WP-CLI, and saves it on the app's security state. Nothing is
 * assumed from earlier installs or deploys.
 *
 * @phpstan-type Component array{slug: string, name: string, status: string, version: string, update_version: string|null}
 */
final class Inventory
{
    public function __construct(private readonly WpCli $cli) {}

    /**
     * @return array{core: string, plugins: list<Component>, themes: list<Component>}
     *
     * @throws InventoryFailed
     */
    public function refresh(Application $app): array
    {
        try {
            $result = $this->cli->run($app, [
                WpCliCommand::coreVersion(),
                WpCliCommand::coreCheckUpdate(),
                WpCliCommand::pluginList(),
                WpCliCommand::themeList(),
            ], timeout: 180);
        } catch (SshException) {
            throw new InventoryFailed("Upentra couldn't connect to {$app->server->name} to read the site's versions.");
        }

        if (! $result->running) {
            throw new InventoryFailed("WordPress isn't running, so its versions couldn't be read.");
        }

        $core = trim((string) ($result->at(0)['output'] ?? ''));
        $core = (string) Str::of($core)->explode("\n")->last();
        if (! $result->ok(0) || preg_match('/^\d+(\.\d+)*/', trim($core)) !== 1) {
            throw new InventoryFailed('WP-CLI could not read the WordPress version: '.Str::limit(trim((string) ($result->at(0)['output'] ?? '')), 200));
        }
        if (! $result->ok(2) || ! is_array($result->json(2))) {
            throw new InventoryFailed('WP-CLI could not list the plugins: '.Str::limit(trim((string) ($result->at(2)['output'] ?? '')), 200));
        }

        if (! $result->ok(3) || ! is_array($result->json(3))) {
            // Without the theme list a scan would wrongly mark theme findings fixed.
            throw new InventoryFailed('WP-CLI could not list the themes: '.Str::limit(trim((string) ($result->at(3)['output'] ?? '')), 200));
        }

        $plugins = self::components($result->json(2));
        $themes = self::components($result->json(3));
        // "checked" false: WordPress couldn't ask WordPress.org, so "up to date" is unknown.
        $update = $result->ok(1)
            ? ['checked' => true, ...(self::coreUpdate($result->json(1)) ?? ['version' => null, 'type' => null])]
            : ['checked' => false, 'version' => null, 'type' => null];

        WpSecurityState::for($app)->forceFill([
            'wp_version' => trim($core),
            'core_update' => $update,
            'plugins' => $plugins,
            'themes' => $themes,
            'inventory_at' => Date::now(),
        ])->save();

        return ['core' => trim($core), 'plugins' => $plugins, 'themes' => $themes];
    }

    /** @return list<Component> */
    public static function components(mixed $rows): array
    {
        $components = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $slug = is_array($row) ? (string) ($row['name'] ?? '') : '';
            // Drop-ins and must-use files (advanced-cache.php…) aren't installable components.
            if (! WpCliCommand::validSlug($slug)) {
                continue;
            }

            $update = trim((string) ($row['update_version'] ?? ''));
            $components[] = [
                'slug' => $slug,
                'name' => Str::limit(strip_tags((string) ($row['title'] ?? $slug)), 120, ''),
                'status' => (string) ($row['status'] ?? 'unknown'),
                'version' => Str::limit((string) ($row['version'] ?? ''), 40, ''),
                'update_version' => $update !== '' ? Str::limit($update, 40, '') : null,
            ];
        }

        return $components;
    }

    /** @return array{version: string, type: string|null}|null */
    private static function coreUpdate(mixed $rows): ?array
    {
        $first = is_array($rows) ? ($rows[0] ?? null) : null;

        return is_array($first) && is_string($first['version'] ?? null)
            ? ['version' => $first['version'], 'type' => is_string($first['update_type'] ?? null) ? $first['update_type'] : null]
            : null;
    }
}
