<?php

declare(strict_types=1);

namespace App\Domains\Applications\Services;

use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Models\EnvironmentVariable;
use App\Domains\Marketplace\Services\ComposeRenderer;

/**
 * Renders the production environment in the format each runtime reads, because they
 * disagree on quoting:
 *
 * - laravel (`.env`): phpdotenv; double-quoted with backslash, quote, dollar and
 *   newline escaped, so values can't break out of their line or expand variables.
 * - node (`.env.node`): the dotenv package, which keeps escapes literally; each value is
 *   wrapped in a quote character it doesn't contain (', ` or ").
 * - docker (`.env.docker`): `docker run --env-file` reads `KEY=value` literally.
 * - compose (`.env.compose`): `docker compose --env-file`, single-quoted literals.
 * - json (`.env.json`): every value, exactly; read when a pm2 process (Node, Rust, Go) is
 *   started, because pm2 itself never reads an env file.
 *
 * The file type isn't known until the app is detected, so all four are written; a value
 * a format can't hold is left out of it and listed by unwritable(), and the deploy of an
 * app of that type stops with a clear message.
 */
final class EnvRenderer
{
    public const FORMATS = ['laravel' => '.env', 'node' => '.env.node', 'docker' => '.env.docker', 'compose' => '.env.compose', 'json' => '.env.json'];

    public function render(Application $app): string
    {
        return $this->formats($app)['laravel'];
    }

    /** @return array{laravel: string, node: string, docker: string, compose: string, json: string} */
    public function formats(Application $app): array
    {
        $values = self::values($app);
        $files = ['laravel' => '', 'node' => '', 'docker' => '', 'compose' => '', 'json' => ''];

        foreach ($values as $key => $value) {
            $files['laravel'] .= $key.'='.self::quote($value)."\n";

            foreach (['node', 'docker', 'compose'] as $format) {
                $line = self::line($format, $key, $value);
                $files[$format] .= $line === null ? '' : $line."\n";
            }
        }

        $files['json'] = json_encode((object) $values, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);

        return $files;
    }

    /** @return list<string> keys whose values the format can't hold */
    public static function unwritable(Application $app, string $format): array
    {
        $keys = [];

        foreach (self::values($app) as $key => $value) {
            if (self::line($format, $key, $value) === null) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    public static function quote(string $value): string
    {
        return '"'.strtr($value, [
            '\\' => '\\\\',
            '"' => '\\"',
            '$' => '\\$',
            "\r" => '',
            "\n" => '\\n',
        ]).'"';
    }

    private static function line(string $format, string $key, string $value): ?string
    {
        return match ($format) {
            'docker' => preg_match('/[\r\n]/', $value) === 1 ? null : "{$key}={$value}",
            'compose' => ComposeRenderer::writable($value) ? "{$key}='{$value}'" : null,
            'node' => self::nodeLine($key, $value),
            'json' => "{$key}=",
            default => throw new \InvalidArgumentException("Unknown env format {$format}."),
        };
    }

    private static function nodeLine(string $key, string $value): ?string
    {
        $value = str_replace("\r", '', $value);

        foreach (["'", '`', '"'] as $quote) {
            if (! str_contains($value, $quote)) {
                return $key.'='.$quote.$value.$quote;
            }
        }

        return null;
    }

    /** @return array<string, string> */
    private static function values(Application $app): array
    {
        return $app->production()->variables()->get()
            ->mapWithKeys(fn (EnvironmentVariable $v) => [$v->key => (string) $v->value])->all();
    }
}
