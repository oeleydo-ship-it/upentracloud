<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Cli;

use InvalidArgumentException;

/**
 * One WP-CLI invocation from a fixed set. There is no way to build a command from free text:
 * every factory fixes the subcommand, and the only variable part, a plugin or theme slug,
 * must be a plain WordPress.org slug. Reads skip loading plugins and themes, so a broken or
 * malicious plugin's code doesn't run when Upentra only looks.
 */
final class WpCliCommand
{
    public const SLUG = '/^[a-z0-9][a-z0-9-]{0,99}$/';

    private const SKIP = ['--skip-plugins', '--skip-themes'];

    /** @param  list<string>  $args */
    private function __construct(public readonly array $args) {}

    public static function coreVersion(): self
    {
        return self::read(['core', 'version']);
    }

    public static function coreCheckUpdate(): self
    {
        return self::read(['core', 'check-update', '--format=json']);
    }

    public static function isInstalled(): self
    {
        return self::read(['core', 'is-installed']);
    }

    public static function siteUrl(): self
    {
        return self::read(['option', 'get', 'siteurl']);
    }

    public static function pluginList(): self
    {
        return self::read(['plugin', 'list', '--format=json', '--fields=name,title,status,version,update_version']);
    }

    public static function themeList(): self
    {
        return self::read(['theme', 'list', '--format=json', '--fields=name,title,status,version,update_version']);
    }

    /** Installs without activating: activation is always a separate, explicit step. */
    public static function pluginInstall(string $slug): self
    {
        return self::read(['plugin', 'install', self::slug($slug)]);
    }

    /** Activation runs the plugin's activation hook, so plugins are loaded. */
    public static function pluginActivate(string $slug): self
    {
        return new self(['wp', 'plugin', 'activate', self::slug($slug)]);
    }

    public static function pluginDeactivate(string $slug): self
    {
        return new self(['wp', 'plugin', 'deactivate', self::slug($slug)]);
    }

    public static function pluginUpdate(string $slug): self
    {
        return self::read(['plugin', 'update', self::slug($slug)]);
    }

    public static function themeUpdate(string $slug): self
    {
        return self::read(['theme', 'update', self::slug($slug)]);
    }

    public static function validSlug(string $slug): bool
    {
        return preg_match(self::SLUG, $slug) === 1;
    }

    /** @param  list<string>  $args */
    private static function read(array $args): self
    {
        return new self(['wp', ...$args, ...self::SKIP]);
    }

    private static function slug(string $slug): string
    {
        if (! self::validSlug($slug)) {
            throw new InvalidArgumentException('Not a valid WordPress plugin or theme slug.');
        }

        return $slug;
    }
}
