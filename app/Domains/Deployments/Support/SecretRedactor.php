<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Support;

use App\Domains\Applications\Models\Application;

/** Masks the app's environment values in deploy output, so a build that prints them doesn't leak them. */
final class SecretRedactor
{
    public const MASK = '••••••';

    /** Shorter values are too likely to be ordinary words or numbers. */
    public const MIN_LENGTH = 8;

    /** @param  list<string>  $secrets  longest first */
    private function __construct(private readonly array $secrets) {}

    public static function for(Application $app): self
    {
        $candidates = [];

        foreach ($app->production()->variables()->get() as $v) {
            $value = (string) $v->value;
            $isSecretKey = preg_match('/(SECRET|PASSWORD|PASSWD|TOKEN|KEY|PIN|PRIVATE|CREDENTIAL)/i', (string) $v->key) === 1;
            $minLen = $isSecretKey ? 6 : self::MIN_LENGTH;
            if (strlen($value) >= $minLen) {
                $candidates[] = $value;
                $encoded = rawurlencode($value);
                if ($encoded !== $value && strlen($encoded) >= $minLen) {
                    $candidates[] = $encoded;
                }
            }
        }

        // The repository access token, as given and as git would put it in a Basic auth header.
        $token = GitCredentials::token($app);
        $tokenForms = $token !== null ? [
            $token,
            rawurlencode($token),
            base64_encode(GitCredentials::username((string) $app->repository_url).':'.$token),
        ] : [];

        foreach ([$app->deploy_key_private, $app->webhook_secret, $app->basic_auth_password_hash, ...$tokenForms] as $credential) {
            if (is_string($credential) && strlen($credential) >= self::MIN_LENGTH) {
                $candidates[] = $credential;
            }
        }

        $secrets = array_values(collect($candidates)
            ->unique()
            ->sortByDesc(fn (string $value) => strlen($value))
            ->all());

        return new self($secrets);
    }

    public function redact(string $text): string
    {
        return $this->secrets === [] ? $text : str_replace($this->secrets, self::MASK, $text);
    }

    /** The longest secret, for refusing an archive that contains it. */
    public function longest(): ?string
    {
        return $this->secrets[0] ?? null;
    }
}
