<?php

declare(strict_types=1);

namespace App\Domains\Applications\Services;

use App\Domains\Applications\Models\Application;
use App\Domains\Marketplace\Models\TemplateInstall;
use App\Domains\Marketplace\Services\WordPressRuntime;
use App\Domains\Servers\Services\PhpVersionManager;
use InvalidArgumentException;
use Symfony\Component\Yaml\Yaml;

/**
 * Unified PHP runtime support for both Git-deployed apps (native PHP-FPM)
 * and PHP-based Marketplace templates (Docker Compose).
 */
final class PhpRuntimeService
{
    /** @var list<string> */
    public const MEMORY_LIMITS = ['128M', '256M', '512M', '1024M', '2048M'];

    /** @var list<string> */
    private const PHP_TEMPLATE_SLUGS = [
        'wordpress',
        'woocommerce',
        'joomla',
        'drupal',
        'matomo',
        'mautic',
        'monica',
        'nextcloud',
        'espocrm',
        'prestashop',
        'dolibarr',
        'freshrss',
        'invoice-ninja',
        'kimai',
        'bagisto',
        'bookstack',
        'flarum',
        'modrix-commerce',
    ];

    /**
     * Whether this application can configure PHP runtime settings (version and/or memory limit).
     */
    public static function supports(Application $app): bool
    {
        if (! $app->isTemplate()) {
            return true;
        }

        return self::supportsTemplate($app->templateInstall);
    }

    /**
     * Allowed PHP version values for this application.
     *
     * @return list<string>
     */
    public static function allowedVersions(Application $app): array
    {
        if (! $app->isTemplate()) {
            return PhpVersionManager::SUPPORTED;
        }

        return self::templateVersions($app->templateInstall);
    }

    /**
     * Whether a Marketplace template install runs on PHP and can accept PHP runtime overrides.
     */
    public static function supportsTemplate(?TemplateInstall $install): bool
    {
        if ($install === null) {
            return false;
        }

        if (WordPressRuntime::supports($install)) {
            return true;
        }

        $slug = strtolower((string) ($install->template?->slug ?? ''));
        if (in_array($slug, self::PHP_TEMPLATE_SLUGS, true)) {
            return true;
        }

        return self::detectPrimaryPhpService($install) !== null;
    }

    /**
     * Supported PHP version tags for a Marketplace template install.
     *
     * @return list<string>
     */
    public static function templateVersions(?TemplateInstall $install): array
    {
        if ($install === null) {
            return [];
        }

        if (WordPressRuntime::supports($install)) {
            return array_keys(WordPressRuntime::IMAGES);
        }

        $service = self::detectPrimaryPhpService($install);
        if ($service === null) {
            return [];
        }

        $image = $service['image'];

        // Official wordpress:<ver>-php<x>-apache (e.g. WooCommerce) and joomla:<ver>-php<x>-apache tags.
        if (preg_match('/^(wordpress|joomla):[0-9.]+-php8\.[1-4]-apache$/', $image) === 1) {
            return ['8.2', '8.3', '8.4'];
        }

        if (preg_match('/^wordpress:[0-9.]+-apache$/', $image) === 1) {
            return ['8.2', '8.3'];
        }

        return [];
    }

    /**
     * Generates the effective compose YAML and optional `upentra.ini` for a Marketplace template deploy.
     *
     * @return array{compose: string, phpIni: string|null}
     */
    public static function releaseForTemplate(Application $app, TemplateInstall $install): array
    {
        if (WordPressRuntime::supports($install)) {
            return WordPressRuntime::release($app, $install);
        }

        if ($app->php_version === null && $app->php_memory_limit === null) {
            return ['compose' => $install->compose, 'phpIni' => null];
        }

        $detected = self::detectPrimaryPhpService($install);
        if ($detected === null) {
            return ['compose' => $install->compose, 'phpIni' => null];
        }

        $compose = Yaml::parse($install->compose);
        if (! is_array($compose) || ! isset($compose['services'][$detected['name']])) {
            return ['compose' => $install->compose, 'phpIni' => null];
        }

        $service = &$compose['services'][$detected['name']];

        if ($app->php_version !== null) {
            $allowed = self::templateVersions($install);
            if ($allowed !== []) {
                if (! in_array($app->php_version, $allowed, true)) {
                    throw new InvalidArgumentException('Unsupported PHP version for this template.');
                }

                $service['image'] = self::rewriteImagePhpVersion($detected['image'], $app->php_version);
            }
        }

        $ini = "expose_php = Off\n";
        if ($app->php_memory_limit !== null) {
            if (! in_array($app->php_memory_limit, self::MEMORY_LIMITS, true)) {
                throw new InvalidArgumentException('Unsupported PHP memory limit.');
            }
            $ini .= "memory_limit = {$app->php_memory_limit}\n";
        }

        $upload = strtoupper($app->client_max_body_size ?: '64m');
        if (! in_array($upload, ['16M', '32M', '64M', '128M', '256M', '512M', '1024M'], true)) {
            throw new InvalidArgumentException('Unsupported PHP upload limit.');
        }
        $ini .= "upload_max_filesize = {$upload}\npost_max_size = {$upload}\n";

        $timeout = $app->proxy_read_timeout > 0 ? $app->proxy_read_timeout : 300;
        $ini .= "max_execution_time = {$timeout}\n";

        $mount = './upentra.ini:/usr/local/etc/php/conf.d/zz-upentra.ini:ro';
        $volumes = is_array($service['volumes'] ?? null) ? $service['volumes'] : [];
        if (! in_array($mount, $volumes, true)) {
            $volumes[] = $mount;
            $service['volumes'] = $volumes;
        }

        return [
            'compose' => Yaml::dump($compose, 12, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK),
            'phpIni' => $ini,
        ];
    }

    /**
     * @return array{name: string, image: string}|null
     */
    private static function detectPrimaryPhpService(TemplateInstall $install): ?array
    {
        $compose = Yaml::parse($install->compose);
        if (! is_array($compose) || ! is_array($compose['services'] ?? null)) {
            return null;
        }

        $skipImages = ['mysql:', 'mariadb:', 'postgres:', 'redis:', 'memcached:', 'nginx:', 'caddy:', 'traefik:'];
        $phpHints = [
            'wordpress', 'joomla', 'drupal', 'matomo', 'mautic', 'monica',
            'nextcloud', 'espocrm', 'prestashop', 'dolibarr', 'freshrss',
            'invoiceninja', 'kimai', 'bagisto', 'bookstack', 'flarum',
            'modrix-commerce', 'php:', '-php8.', '-apache', '-fpm',
        ];

        foreach ($compose['services'] as $name => $def) {
            if (! is_string($name) || ! is_array($def)) {
                continue;
            }

            $image = strtolower(trim((string) ($def['image'] ?? '')));
            if ($image === '') {
                continue;
            }

            $isInfra = false;
            foreach ($skipImages as $prefix) {
                if (str_starts_with($image, $prefix)) {
                    $isInfra = true;
                    break;
                }
            }
            if ($isInfra) {
                continue;
            }

            foreach ($phpHints as $hint) {
                if (str_contains($image, $hint)) {
                    return ['name' => $name, 'image' => trim((string) $def['image'])];
                }
            }
        }

        return null;
    }

    private static function rewriteImagePhpVersion(string $image, string $phpVersion): string
    {
        if (preg_match('/^(wordpress|joomla):([0-9.]+)-php8\.[1-4]-apache$/', $image, $m) === 1) {
            return "{$m[1]}:{$m[2]}-php{$phpVersion}-apache";
        }

        if (preg_match('/^(wordpress):([0-9.]+)-apache$/', $image, $m) === 1) {
            return "{$m[1]}:{$m[2]}-php{$phpVersion}-apache";
        }

        return $image;
    }
}
