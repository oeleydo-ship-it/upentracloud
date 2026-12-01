<?php

declare(strict_types=1);

namespace App\Domains\Platform\Install;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Encryption\Encrypter;

/**
 * A fresh upload (cPanel release zip) has no .env and no APP_KEY, so sessions,
 * cookies and the cache can't work yet. Until the installer writes .env, web
 * requests run on files, with a key kept in storage/installer.key; the installer
 * puts that key in .env so the visitor's session survives the switch.
 *
 * Installs configured through real environment variables (Laravel Cloud,
 * containers) have an APP_KEY and never enter this mode.
 */
final class InstallerEnvironment
{
    public static function needsEnvironment(Application $app): bool
    {
        return ! file_exists($app->environmentFilePath()) && blank(config('app.key'));
    }

    public static function apply(Application $app): void
    {
        if (! self::needsEnvironment($app)) {
            return;
        }

        config([
            'install.needs_environment' => true,
            'app.name' => 'Upentra', // config/app.php falls back to "Laravel" without APP_NAME
            'app.key' => self::key($app),
            'app.env' => 'production',
            'app.debug' => false,
            'session.driver' => 'file',
            'cache.default' => 'file',
            'queue.default' => 'sync',
            'broadcasting.default' => 'log',
            'logging.default' => 'single',
        ]);
    }

    public static function key(Application $app): string
    {
        $path = $app->storagePath('installer.key');

        if (is_file($path)) {
            $key = trim((string) file_get_contents($path));

            if ($key !== '') {
                return $key;
            }
        }

        $key = 'base64:'.base64_encode(Encrypter::generateKey((string) config('app.cipher', 'AES-256-CBC')));
        @file_put_contents($path, $key, LOCK_EX);

        return $key;
    }
}
