<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Marketplace\Models\Template;
use App\Domains\Marketplace\Models\TemplateInstall;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Domains\WordPressSecurity\Models\WpVulnerability;
use App\Domains\WordPressSecurity\Models\WpVulnerabilitySoftware;
use App\Models\User;
use Illuminate\Support\Str;

/** An app installed from the marketplace template with this slug (wordpress, woocommerce, ghost…). */
function templateApp(string $slug = 'wordpress', array $attributes = []): Application
{
    $template = Template::query()->where('slug', $slug)->first()
        ?? Template::factory()->create(['slug' => $slug, 'name' => ucfirst($slug)]);

    $app = Application::factory()->create([
        'source' => 'template',
        'repository_url' => null,
        'port_blue' => 8100,
        ...$attributes,
    ]);

    TemplateInstall::query()->forceCreate([
        'team_id' => $app->team_id,
        'application_id' => $app->id,
        'template_id' => $template->id,
        'template_version' => '6.7.1',
        'compose' => 'services: {}',
    ]);

    return $app->fresh();
}

/** Fakes a WordPress app that is ready and has this inventory, for scan and plugin tests. */
function fakeWordPress(FakeSshService $ssh, array $plugins = [], string $core = '6.7.1', ?string $coreUpdate = null, string $noise = '', bool $updateCheckFails = false, bool $themeListFails = false, array $themes = ['twentytwentyfive' => '1.0']): FakeSshService
{
    $ssh->clearResponses();

    $ssh->respondTo('/is-installed/', new CommandResult(0, "##UPENTRA_CMD 0\n\n##UPENTRA_EXIT 0 0\n##UPENTRA_CMD 1\nhttps://example.test\n##UPENTRA_EXIT 1 0\n##UPENTRA_HTTP 200\n", false));

    $pluginRows = array_map(fn (string $slug, array|string $p) => [
        'name' => $slug,
        'title' => is_array($p) ? ($p['title'] ?? ucfirst($slug)) : ucfirst($slug),
        'status' => is_array($p) ? ($p['status'] ?? 'active') : 'active',
        'version' => is_array($p) ? $p['version'] : $p,
        'update_version' => is_array($p) ? ($p['update_version'] ?? '') : '',
    ], array_keys($plugins), $plugins);

    $updates = $coreUpdate === null ? '[]' : json_encode([['version' => $coreUpdate, 'update_type' => 'minor', 'package_url' => 'x']]);
    $themeRows = json_encode(array_map(fn (string $slug, string $version) => ['name' => $slug, 'title' => ucfirst($slug), 'status' => 'active', 'version' => $version, 'update_version' => ''], array_keys($themes), $themes));

    $ssh->respondTo('/check-update/', new CommandResult(0, implode("\n", [
        '##UPENTRA_CMD 0', $core, '##UPENTRA_EXIT 0 0',
        '##UPENTRA_CMD 1', $updateCheckFails ? 'Error: Failed to get latest version (HTTP code 0).' : $noise.$updates, '##UPENTRA_EXIT 1 '.($updateCheckFails ? 1 : 0),
        '##UPENTRA_CMD 2', $noise.json_encode($pluginRows), '##UPENTRA_EXIT 2 0',
        '##UPENTRA_CMD 3', $themeListFails ? 'PHP Fatal error: in functions.php' : $themeRows, '##UPENTRA_EXIT 3 '.($themeListFails ? 255 : 0),
    ])."\n", false));

    return $ssh;
}

function advisory(string $type, string $slug, array $ranges, array $attributes = [], array $patched = []): WpVulnerability
{
    $vulnerability = WpVulnerability::query()->create([
        'uuid' => (string) Str::uuid(),
        'title' => "{$slug} advisory",
        'cvss_rating' => 'High',
        'informational' => false,
        ...$attributes,
    ]);

    WpVulnerabilitySoftware::query()->create([
        'vulnerability_uuid' => $vulnerability->uuid,
        'type' => $type,
        'slug' => $slug,
        'name' => ucfirst($slug),
        'affected_versions' => $ranges,
        'patched_versions' => $patched,
        'remediation' => 'Update.',
    ]);

    return $vulnerability;
}

function upTo(string $version, bool $inclusive = true): array
{
    return ["* - {$version}" => ['from_version' => '*', 'from_inclusive' => true, 'to_version' => $version, 'to_inclusive' => $inclusive]];
}

function inventory(?string $core = null, array $plugins = [], array $themes = []): array
{
    $rows = fn (array $items) => array_map(fn (string $slug, string $version) => ['slug' => $slug, 'name' => ucfirst($slug), 'version' => $version], array_keys($items), $items);

    return ['core' => $core, 'plugins' => $rows($plugins), 'themes' => $rows($themes)];
}

/** The app team's owner, with the team selected. */
function appOwner(Application $app): User
{
    $owner = User::query()->findOrFail(Team::query()->whereKey($app->team_id)->value('owner_id'));
    $owner->forceFill(['current_team_id' => $app->team_id])->save();

    return $owner;
}

/** A member of the app's team with this role, with the team selected. */
function teamMember(Application $app, TeamRole $role): User
{
    $user = User::factory()->create();
    Team::query()->whereKey($app->team_id)->sole()->members()->attach($user, ['role' => $role->value]);
    $user->forceFill(['current_team_id' => $app->team_id])->save();

    return $user;
}
