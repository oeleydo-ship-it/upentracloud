<?php

declare(strict_types=1);

namespace App\Domains\Applications\Services;

use App\Domains\Applications\Models\Application;
use App\Domains\Shared\Support\Shell;

/**
 * The Laravel dashboards Upentra puts behind a login of its own: Horizon (/horizon) and
 * Pulse (/pulse). For each, nginx asks for the username and password stored on the app and
 * passes the signed-in name to PHP as UPENTRA_{NAME}_USER, which a client can't set itself
 * (request headers arrive as HTTP_*). A small provider written into the release makes the
 * dashboard's gate (viewHorizon / viewPulse) admit exactly those requests, because by default
 * both dashboards deny everyone outside the `local` environment.
 */
final class AppDashboards
{
    public const NAMES = ['horizon', 'pulse'];

    public const USERNAME = '/^[A-Za-z0-9._-]{1,64}$/';

    /**
     * Replaces Horizon's own provider when the release has none, has Upentra's, or has one the
     * repository doesn't track (Horizon's stub from an earlier `horizon:install`).
     */
    private const HORIZON_PROVIDER = <<<'PHP'
        <?php

        namespace App\Providers;

        use Illuminate\Support\Facades\Gate;
        use Laravel\Horizon\HorizonApplicationServiceProvider;

        /**
         * Managed by Upentra. nginx protects /horizon with the Horizon username and password
         * shown in Upentra, and tells Laravel who signed in through UPENTRA_HORIZON_USER.
         */
        class HorizonServiceProvider extends HorizonApplicationServiceProvider
        {
            protected function gate(): void
            {
                Gate::define('viewHorizon', function ($user = null) {
                    return (string) request()->server('UPENTRA_HORIZON_USER', '') !== '';
                });
            }
        }

        PHP;

    /**
     * Its own file, so it never touches the repository's providers. It boots after Pulse's
     * provider, so its viewPulse gate is the one that counts. The dashboard refreshes through
     * Livewire's update route, which nginx doesn't guard but which runs the same gate, so the
     * session that signed in on /pulse is remembered and admitted there.
     */
    private const PULSE_PROVIDER = <<<'PHP'
        <?php

        namespace App\Providers;

        use Illuminate\Support\Facades\Gate;
        use Illuminate\Support\ServiceProvider;

        /**
         * Managed by Upentra. nginx protects /pulse with the Pulse username and password
         * shown in Upentra, and tells Laravel who signed in through UPENTRA_PULSE_USER.
         */
        class UpentraPulseServiceProvider extends ServiceProvider
        {
            public function boot(): void
            {
                Gate::define('viewPulse', function ($user = null) {
                    $request = request();
                    $signedIn = (string) $request->server('UPENTRA_PULSE_USER', '');

                    if ($signedIn !== '') {
                        if ($request->hasSession()) {
                            $request->session()->put('upentra_pulse_user', $signedIn);
                        }

                        return true;
                    }

                    return $request->hasSession() && $request->session()->get('upentra_pulse_user') !== null;
                });
            }
        }

        PHP;

    public static function label(string $name): string
    {
        return match ($name) {
            'horizon' => 'Horizon',
            'pulse' => 'Pulse',
            default => throw new \InvalidArgumentException("Unknown dashboard {$name}"),
        };
    }

    /** Horizon is a service; Pulse is a Composer plugin. */
    public static function enabled(Application $app, string $name): bool
    {
        return match ($name) {
            'horizon' => ($app->laravel_services['horizon'] ?? false) === true,
            'pulse' => in_array('laravel/pulse', $app->laravel_plugins ?? [], true),
            default => false,
        };
    }

    public static function username(Application $app, string $name): ?string
    {
        $value = $app->getAttribute("{$name}_user");

        return is_string($value) && $value !== '' ? $value : null;
    }

    public static function password(Application $app, string $name): ?string
    {
        $value = $app->getAttribute("{$name}_password");

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** On, with a username nginx accepts and a password. */
    public static function isProtected(Application $app, string $name): bool
    {
        return self::enabled($app, $name)
            && preg_match(self::USERNAME, (string) self::username($app, $name)) === 1
            && self::password($app, $name) !== null;
    }

    /** @return list<string> */
    public static function protectedNames(Application $app): array
    {
        return array_values(array_filter(self::NAMES, fn (string $name) => self::isProtected($app, $name)));
    }

    /** @return list<string> */
    public static function enabledNames(Application $app): array
    {
        return array_values(array_filter(self::NAMES, fn (string $name) => self::enabled($app, $name)));
    }

    /**
     * Shell, run in a release, that puts the dashboard's gate provider in place and registers it.
     * Uses $PHP_BIN, the app's PHP version, where the calling script sets it.
     */
    public static function installScript(string $name): string
    {
        return match ($name) {
            'horizon' => self::horizonScript(),
            'pulse' => self::pulseScript(),
            default => throw new \InvalidArgumentException("Unknown dashboard {$name}"),
        };
    }

    private static function horizonScript(): string
    {
        return implode("\n", [
            'horizon_provider=app/Providers/HorizonServiceProvider.php',
            'if [ ! -f "$horizon_provider" ] \\',
            '    || grep -qF '.Shell::quote('Managed by Upentra').' "$horizon_provider" \\',
            // safe.directory: the release may belong to another user than the one running this.
            '    || { [ -d .git ] && git -c safe.directory="$PWD" rev-parse --git-dir >/dev/null 2>&1 \\',
            '        && ! git -c safe.directory="$PWD" ls-files --error-unmatch "$horizon_provider" >/dev/null 2>&1; }; then',
            '    if [ ! -f "$horizon_provider" ]; then "${PHP_BIN:-php}" artisan horizon:install --no-interaction || true; fi',
            '    mkdir -p app/Providers',
            "    printf '%s' ".self::encoded(self::HORIZON_PROVIDER).' | base64 -d > "$horizon_provider"',
            self::register('HorizonServiceProvider', '    '),
            '    echo "Upentra Horizon gate installed."',
            'else',
            '    echo "The repository has its own HorizonServiceProvider; its viewHorizon gate decides who gets in."',
            'fi',
        ]);
    }

    private static function pulseScript(): string
    {
        return implode("\n", [
            'mkdir -p app/Providers',
            "printf '%s' ".self::encoded(self::PULSE_PROVIDER).' | base64 -d > app/Providers/UpentraPulseServiceProvider.php',
            self::register('UpentraPulseServiceProvider', ''),
            'echo "Upentra Pulse gate installed."',
            // Pulse doesn't load its migration itself. Running it from the package keeps one fixed
            // name in the migrations table; publishing would add a new timestamped copy each deploy.
            'if [ -d vendor/laravel/pulse/database/migrations ]; then',
            '    "${PHP_BIN:-php}" artisan migrate --force --no-interaction --path=vendor/laravel/pulse/database/migrations \\',
            '        || echo "Pulse tables were not created; they may already exist from a published migration." >&2',
            'fi',
        ]);
    }

    /** Laravel 11+ lists providers in bootstrap/providers.php; add ours there once. */
    private static function register(string $class, string $indent): string
    {
        $php = 'require "vendor/autoload.php"; Illuminate\Support\ServiceProvider::addProviderToBootstrapFile("App\\\\Providers\\\\'.$class.'", "bootstrap/providers.php");';

        return implode("\n", [
            "{$indent}if [ -f bootstrap/providers.php ] && ! grep -qF {$class} bootstrap/providers.php; then",
            "{$indent}    \"\${PHP_BIN:-php}\" -r ".Shell::quote($php).' || true',
            "{$indent}fi",
        ]);
    }

    /** Base64, with LF line endings even when this file was checked out with CRLF. */
    private static function encoded(string $php): string
    {
        return Shell::quote(base64_encode(str_replace("\r\n", "\n", $php)));
    }
}
