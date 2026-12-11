<?php

declare(strict_types=1);

namespace App\Domains\Marketplace\Services;

use App\Domains\Applications\Models\Application;
use App\Domains\Domains\Services\PreviewUrl;
use App\Domains\Marketplace\Models\Template;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Turns a template into what goes on the server: the compose file keeps `${VAR}`
 * references, and the values live only in a 0600 `.env` next to it (compose reads it
 * for interpolation), so secrets never appear in the compose file, scripts or output.
 */
final class ComposeRenderer
{
    private const MAX_VALUE = 500;

    public static function placeholdersToVariables(string $compose): string
    {
        return (string) preg_replace('/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/', '${$1}', $compose);
    }

    public function compose(Template $template): string
    {
        return self::placeholdersToVariables($template->docker_template);
    }

    /**
     * Compose `.env` lines. Single-quoted values are taken literally by compose, so `$`,
     * backticks and double quotes are safe; a single quote or line break can't be
     * represented and is refused.
     *
     * @param  array<string, string>  $values
     *
     * @throws InvalidArgumentException
     */
    public function envFile(array $values): string
    {
        $lines = '';

        foreach ($values as $key => $value) {
            if (! self::writable($value)) {
                throw new InvalidArgumentException("The value of {$key} can't contain quotes or line breaks, or end with a backslash.");
            }

            $lines .= "{$key}='{$value}'\n";
        }

        return $lines;
    }

    /**
     * Values for the template's declared variables: generated secrets, then what the
     * customer entered, then defaults. Reserved values are added at deploy time.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, string>
     *
     * @throws ValidationException
     */
    public function values(Template $template, array $input): array
    {
        $values = [];
        $errors = [];

        foreach ($template->environment_variables as $variable) {
            $key = $variable['key'];
            $label = $variable['label'];

            if ($variable['generate'] !== 'none') {
                $values[$key] = self::random();

                continue;
            }

            $value = $input[$key] ?? null;
            $value = is_scalar($value) ? trim((string) $value) : '';
            $value = $value === '' ? (string) ($variable['default'] ?? '') : $value;

            $error = match (true) {
                $value === '' && $variable['required'] => 'Enter '.Str::lower($label).'.',
                ! self::writable($value) => "{$label} can't contain quotes or line breaks, or end with a backslash.",
                mb_strlen($value) > self::MAX_VALUE => "{$label} must be ".self::MAX_VALUE.' characters or fewer.',
                default => null,
            };

            if ($error !== null) {
                $errors["values.{$key}"] = $error;

                continue;
            }

            $values[$key] = $value;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $values;
    }

    /** @return array{UPENTRA_PORT: string, UPENTRA_DOMAIN: string, UPENTRA_URL: string} */
    public function reserved(Application $app): array
    {
        // The free address, or the custom domain once the free one is switched off.
        $domain = (string) (PreviewUrl::hidden($app)
            ? PreviewUrl::liveCustomDomain($app)?->hostname
            : $app->domains()->where('kind', 'platform')->value('hostname'));

        return [
            'UPENTRA_PORT' => (string) $app->port_blue,
            'UPENTRA_DOMAIN' => $domain,
            'UPENTRA_URL' => 'https://'.$domain,
        ];
    }

    /**
     * Whether compose can read the value back from a single-quoted .env line: a quote or
     * line break ends it early, and a trailing backslash escapes the closing quote.
     */
    public static function writable(string $value): bool
    {
        return preg_match("/['\r\n]/", $value) !== 1 && ! str_ends_with($value, '\\');
    }

    /** 32 letters and digits: safe in every app's config, URLs and connection strings. */
    public static function random(): string
    {
        do {
            $value = preg_replace('/[^A-Za-z0-9]/', '', Str::random(48));
        } while (strlen((string) $value) < 32);

        return substr((string) $value, 0, 32);
    }
}
