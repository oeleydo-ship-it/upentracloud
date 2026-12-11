<?php

declare(strict_types=1);

namespace App\Domains\Marketplace\Services;

use App\Domains\Applications\Models\Application;
use App\Domains\Marketplace\Models\TemplateInstall;
use InvalidArgumentException;
use Symfony\Component\Yaml\Yaml;

final class WordPressRuntime
{
    private const IMAGE = 'wordpress:6.7.1-apache';

    public const IMAGES = [
        '8.2' => 'wordpress:6.7.1-php8.2-apache',
        '8.3' => 'wordpress:6.7.1-php8.3-apache',
    ];

    public const MEMORY = ['128M', '256M', '512M', '1024M', '2048M'];

    public static function supports(?TemplateInstall $install): bool
    {
        if ($install?->template->slug !== 'wordpress') {
            return false;
        }

        $compose = Yaml::parse($install->compose);

        return ($compose['services']['wordpress']['image'] ?? null) === self::IMAGE;
    }

    /** @return array{compose: string, phpIni: string|null} */
    public static function release(Application $app, TemplateInstall $install): array
    {
        if ($app->php_version === null && $app->php_memory_limit === null) {
            return ['compose' => $install->compose, 'phpIni' => null];
        }

        if (! self::supports($install)) {
            throw new InvalidArgumentException('This template no longer supports the saved PHP configuration. Reset the PHP settings before deploying.');
        }

        $compose = Yaml::parse($install->compose);
        $service = &$compose['services']['wordpress'];
        if ($app->php_version !== null) {
            $service['image'] = self::IMAGES[$app->php_version] ?? throw new InvalidArgumentException('Unsupported PHP version.');
        }

        $ini = "expose_php = Off\n";
        if ($app->php_memory_limit !== null) {
            if (! in_array($app->php_memory_limit, self::MEMORY, true)) {
                throw new InvalidArgumentException('Unsupported PHP memory limit.');
            }
            $ini .= "memory_limit = {$app->php_memory_limit}\n";
        }

        $upload = strtoupper($app->client_max_body_size ?: '64m');
        if (! in_array($upload, ['16M', '32M', '64M', '128M', '256M', '512M', '1024M'], true)) {
            throw new InvalidArgumentException('Unsupported PHP upload limit.');
        }
        $ini .= "upload_max_filesize = {$upload}\npost_max_size = {$upload}\n";

        $service['volumes'][] = './upentra.ini:/usr/local/etc/php/conf.d/zz-upentra.ini:ro';

        return ['compose' => Yaml::dump($compose, 12, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK), 'phpIni' => $ini];
    }
}
