<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Services;

/**
 * Slack and Discord incoming-webhook URLs. The panel POSTs to them from its own network, so
 * any other host (an internal address, the cloud metadata service, Redis on localhost) would
 * turn a notification channel into a way to reach the panel's private network. Only the
 * services' own https webhook hosts are accepted, checked when the channel is saved and
 * again before every send (channels saved before this check existed).
 */
final class WebhookUrl
{
    /** @var array<string, list<string>> */
    public const HOSTS = [
        'slack' => ['hooks.slack.com'],
        'discord' => ['discord.com', 'discordapp.com', 'ptb.discord.com', 'canary.discord.com'],
    ];

    /** A reason the URL is not allowed for this channel type, or null when it is. */
    public static function problem(string $type, string $url): ?string
    {
        $hosts = self::HOSTS[$type] ?? null;
        if ($hosts === null) {
            return 'This channel type does not use a webhook URL.';
        }

        $label = $type === 'slack' ? 'Slack' : 'Discord';
        $example = $type === 'slack' ? 'https://hooks.slack.com/services/…' : 'https://discord.com/api/webhooks/…';
        $parts = parse_url($url);

        if (! is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || ! isset($parts['host'])) {
            return "Enter the {$label} webhook URL, like {$example}";
        }

        if (isset($parts['user']) || isset($parts['pass']) || (isset($parts['port']) && (int) $parts['port'] !== 443)) {
            return "Enter the {$label} webhook URL exactly as {$label} shows it, like {$example}";
        }

        if (! in_array(strtolower($parts['host']), $hosts, true)) {
            return "That isn't a {$label} webhook address. It should start with {$example}";
        }

        $path = $parts['path'] ?? '';
        $pathOk = $type === 'slack'
            ? str_starts_with($path, '/services/') || str_starts_with($path, '/workflows/') || str_starts_with($path, '/triggers/')
            : str_starts_with($path, '/api/webhooks/');

        return $pathOk ? null : "That isn't a {$label} webhook address. It should start with {$example}";
    }

    public static function allowed(string $type, string $url): bool
    {
        return self::problem($type, $url) === null;
    }
}
