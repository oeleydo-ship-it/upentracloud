<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Support;

use App\Domains\Applications\Models\Application;
use Illuminate\Contracts\Encryption\DecryptException;

/**
 * What a clone script needs to authenticate to a private https repository with the app's
 * access token. The token goes to git through a credential helper that reads it from the
 * script's environment, so it is never part of a command line, the remote URL or .git/config.
 * SSH (git@) addresses use the deploy key instead and get no token.
 */
final class GitCredentials
{
    /** @return array{gitUser: string|null, gitToken: string|null} */
    public static function scriptData(Application $app): array
    {
        $token = self::token($app);

        if ($token === null || ! str_starts_with((string) $app->repository_url, 'https://')) {
            return ['gitUser' => null, 'gitToken' => null];
        }

        return ['gitUser' => self::username((string) $app->repository_url), 'gitToken' => $token];
    }

    /** The username each host expects alongside an access token. */
    public static function username(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return match (true) {
            $host === 'bitbucket.org' => 'x-token-auth',
            str_contains($host, 'gitlab') => 'oauth2',
            default => 'x-access-token',
        };
    }

    /** The stored token, or null when there is none or it can't be decrypted (APP_KEY changed). */
    public static function token(Application $app): ?string
    {
        try {
            $token = $app->repository_token;
        } catch (DecryptException) { // @phpstan-ignore catch.neverThrown (the 'encrypted' cast throws it)
            return null;
        }

        return is_string($token) && $token !== '' ? $token : null;
    }
}
