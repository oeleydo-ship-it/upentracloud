<?php

declare(strict_types=1);

namespace App\Domains\Marketplace\Services;

use App\Domains\Marketplace\Models\Template;

/**
 * How a customer signs in to an app installed from the marketplace.
 *
 * A template's `admin` block either names the administrator account Upentra sets up while
 * installing (`username` and `password`, which may use the template's {{VARIABLES}}, so a
 * generated password is unique to each install), or says the app asks for its first account
 * in its own setup screen (`first_visit: true`). render() turns the block into the concrete
 * login stored, encrypted, on the install and shown on the app's page.
 *
 * @phpstan-type Spec array{setup: 'credentials'|'first_visit', login_path: string, username: string|null, password: string|null, username_label: string, password_label: string, note: string|null}
 */
final class AdminLogin
{
    public const CREDENTIALS = 'credentials';

    public const FIRST_VISIT = 'first_visit';

    private const PLACEHOLDER = '/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/';

    /**
     * The block from a template file or form, in its stored shape; null when there is none.
     *
     * @return Spec|null
     */
    public static function normalize(mixed $raw): ?array
    {
        if (! is_array($raw) || $raw === []) {
            return null;
        }

        $firstVisit = (bool) ($raw['first_visit'] ?? false);
        $text = static fn (string $key): ?string => isset($raw[$key]) && is_scalar($raw[$key]) && trim((string) $raw[$key]) !== ''
            ? trim((string) $raw[$key]) : null;

        return [
            'setup' => $firstVisit ? self::FIRST_VISIT : self::CREDENTIALS,
            'login_path' => '/'.ltrim($text('login_path') ?? '/', '/'),
            'username' => $firstVisit ? null : $text('username'),
            'password' => $firstVisit ? null : $text('password'),
            'username_label' => $text('username_label') ?? 'Username',
            'password_label' => $text('password_label') ?? 'Password',
            'note' => $text('note'),
        ];
    }

    /**
     * Problems with a normalized block, worded for the person who wrote the template.
     *
     * @param  Spec|null  $spec
     * @param  list<array{key: string}>  $variables
     * @return list<string>
     */
    public function errors(?array $spec, array $variables): array
    {
        if ($spec === null) {
            return [];
        }

        $errors = [];

        if ($spec['setup'] === self::CREDENTIALS && $spec['password'] === null) {
            $errors[] = 'The admin login needs a password, or first_visit: true if the app asks for its first account itself.';
        }

        if (preg_match('/^\/[A-Za-z0-9\/._~#?=&%-]*$/', $spec['login_path']) !== 1) {
            $errors[] = "The admin login path {$spec['login_path']} isn't a plain URL path.";
        }

        $declared = array_column($variables, 'key');

        foreach (['username', 'password'] as $field) {
            preg_match_all(self::PLACEHOLDER, (string) $spec[$field], $matches);

            foreach ($matches[1] as $used) {
                if (! in_array($used, $declared, true) && ! in_array($used, Template::RESERVED, true)) {
                    $errors[] = "The admin {$field} uses {{{$used}}}, which isn't declared.";
                }
            }
        }

        return $errors;
    }

    /**
     * The login for one install: placeholders filled from that install's values. Null when
     * there is no block or a value it needs is missing (for example an install made before
     * the template set up an admin account), so the page never shows a wrong password.
     *
     * @param  Spec|null  $spec
     * @param  array<string, string>  $values
     * @return Spec|null
     */
    public function render(?array $spec, array $values): ?array
    {
        if ($spec === null) {
            return null;
        }

        $missing = false;
        $fill = static function (?string $text) use ($values, &$missing): ?string {
            if ($text === null) {
                return null;
            }

            return (string) preg_replace_callback(self::PLACEHOLDER, static function (array $m) use ($values, &$missing): string {
                $value = $values[$m[1]] ?? '';
                $missing = $missing || $value === '';

                return $value;
            }, $text);
        };

        $rendered = [...$spec, 'username' => $fill($spec['username']), 'password' => $fill($spec['password'])];

        return $missing ? null : $rendered;
    }
}
