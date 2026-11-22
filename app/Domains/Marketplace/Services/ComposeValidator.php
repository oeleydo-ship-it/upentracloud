<?php

declare(strict_types=1);

namespace App\Domains\Marketplace\Services;

use App\Domains\Marketplace\Models\Template;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Checks a marketplace template is safe to run on a customer's server. Templates are
 * written by super admins, but they run next to the customer's other apps on a host
 * Upentra manages, so the file is checked against allow-lists: only known-safe service
 * settings, plain named volumes and networks, inline config files, pinned images and
 * one published port on localhost. Settings Compose adds later are refused until they
 * are reviewed and added here. Every message is shown to the admin as-is.
 */
final class ComposeValidator
{
    /** Service settings that stay inside the container and its own project. */
    private const ALLOWED_SERVICE_KEYS = [
        'image', 'restart', 'command', 'entrypoint', 'environment', 'ports', 'volumes', 'depends_on',
        'healthcheck', 'working_dir', 'user', 'labels', 'expose', 'networks', 'ulimits', 'stop_grace_period',
        'stop_signal', 'tmpfs', 'shm_size', 'init', 'read_only', 'mem_limit', 'mem_reservation', 'cpus',
        'hostname', 'extra_hosts', 'configs',
    ];

    private const ALLOWED_TOP_LEVEL = ['services', 'volumes', 'networks', 'configs'];

    private const NAMED_VOLUME = '/^[A-Za-z0-9][A-Za-z0-9_.-]*$/';

    private const VARIABLE_KEY = '/^[A-Z][A-Z0-9_]*$/';

    /**
     * @param  list<array{key: string, label?: string, default?: string|null, required?: bool, generate?: string}>  $variables
     * @return list<string>
     */
    public function errors(string $compose, array $variables, int $webPort): array
    {
        $errors = [...$this->variableErrors($compose, $variables)];

        if (str_contains(str_replace('$$', '', $compose), '$')) {
            $errors[] = 'Use {{NAME}} placeholders instead of $ variables. Write $$ for a literal dollar sign.';
        }

        try {
            $parsed = Yaml::parse(ComposeRenderer::placeholdersToVariables($compose));
        } catch (ParseException) {
            return [...$errors, "The compose file isn't valid YAML."];
        }

        if (! is_array($parsed) || ! isset($parsed['services']) || ! is_array($parsed['services']) || $parsed['services'] === []) {
            return [...$errors, 'The compose file needs at least one service.'];
        }

        foreach (array_keys($parsed) as $key) {
            if (! in_array($key, self::ALLOWED_TOP_LEVEL, true) && ! str_starts_with((string) $key, 'x-')) {
                $errors[] = "The compose file can't use {$key}.";
            }
        }

        foreach ((array) ($parsed['volumes'] ?? []) as $volume => $body) {
            if (! self::plain($body)) {
                $errors[] = "Volume {$volume} can only be a plain named volume.";
            }
        }

        $networks = ['default'];

        foreach ((array) ($parsed['networks'] ?? []) as $network => $body) {
            $networks[] = (string) $network;

            if (! self::plain($body)) {
                $errors[] = "Network {$network} can only be a plain network.";
            }
        }

        $configs = [];

        foreach ((array) ($parsed['configs'] ?? []) as $config => $body) {
            $configs[] = (string) $config;

            if (! is_array($body) || array_keys($body) !== ['content'] || ! is_string($body['content'])) {
                $errors[] = "Config {$config} must have its content written inline.";
            }
        }

        $ports = [];

        foreach ($parsed['services'] as $name => $service) {
            if (! is_array($service)) {
                $errors[] = "Service {$name} is empty.";

                continue;
            }

            foreach (array_keys($service) as $key) {
                if (! in_array($key, self::ALLOWED_SERVICE_KEYS, true) && ! str_starts_with((string) $key, 'x-')) {
                    $errors[] = "Service {$name} uses {$key}, which is not allowed.";
                }
            }

            $image = $service['image'] ?? null;

            if (! is_string($image) || ! self::pinned($image)) {
                $shown = is_string($image) ? $image : '';
                $errors[] = "Service {$name} must use an image with a version tag, not \"{$shown}\".";
            }

            foreach ((array) ($service['volumes'] ?? []) as $volume) {
                $source = self::volumeSource($volume);

                if ($source !== null) {
                    $errors[] = "Service {$name} mounts a host path ({$source}). Use a named volume.";
                }
            }

            foreach (self::serviceNetworks($service['networks'] ?? []) as $network) {
                if ($network === null || ! in_array($network, $networks, true)) {
                    $errors[] = "Service {$name} joins network ".($network ?? '?').', which is not declared.';
                }
            }

            foreach ((array) ($service['configs'] ?? []) as $config) {
                $source = is_array($config) ? ($config['source'] ?? null) : $config;
                $extra = is_array($config) ? array_diff(array_keys($config), ['source', 'target', 'mode']) : [];

                if (! is_string($source) || ! in_array($source, $configs, true) || $extra !== []) {
                    $errors[] = "Service {$name} uses a config that isn't declared inline.";
                }
            }

            foreach ((array) ($service['ports'] ?? []) as $port) {
                $ports[] = is_array($port) ? (string) json_encode($port) : (string) $port;
            }
        }

        if ($ports !== ['127.0.0.1:${UPENTRA_PORT}:'.$webPort]) {
            $errors[] = "Publish only the web port, as \"127.0.0.1:{{UPENTRA_PORT}}:{$webPort}\" on the web service.";
        }

        return array_values(array_unique($errors));
    }

    /**
     * @param  list<array{key: string, generate?: string}>  $variables
     * @return list<string>
     */
    private function variableErrors(string $compose, array $variables): array
    {
        $errors = [];
        $declared = [];

        foreach ($variables as $variable) {
            $key = $variable['key'];

            if (in_array($key, Template::RESERVED, true)) {
                $errors[] = "{$key} is set by Upentra and can't be declared.";
            } elseif (preg_match(self::VARIABLE_KEY, $key) !== 1) {
                $errors[] = "{$key} isn't a valid variable name. Use capital letters, numbers and underscores.";
            } elseif (in_array($key, $declared, true)) {
                $errors[] = "{$key} is declared twice.";
            }

            if (! in_array($variable['generate'] ?? 'none', ['password', 'secret', 'none'], true)) {
                $errors[] = "{$key} has an unknown generate value.";
            }

            $declared[] = $key;
        }

        preg_match_all('/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/', $compose, $matches);

        foreach (array_unique($matches[1]) as $used) {
            if (! in_array($used, $declared, true) && ! in_array($used, Template::RESERVED, true)) {
                $errors[] = "{{{$used}}} is used but not declared.";
            }
        }

        return $errors;
    }

    /** A top-level volume or network declared with no options (`name:` or `name: {}`). */
    private static function plain(mixed $body): bool
    {
        return $body === null || $body === [];
    }

    /**
     * Network names a service joins: a list of names, or a map of name => null|{aliases}.
     *
     * @return list<string|null> null for an entry that isn't a plain name
     */
    private static function serviceNetworks(mixed $networks): array
    {
        if (! is_array($networks)) {
            return [null];
        }

        if (array_is_list($networks)) {
            return array_map(fn ($n) => is_string($n) ? $n : null, $networks);
        }

        $names = [];

        foreach ($networks as $name => $options) {
            $ok = $options === null || (is_array($options) && array_diff(array_keys($options), ['aliases']) === []);
            $names[] = $ok ? (string) $name : null;
        }

        return $names;
    }

    private static function pinned(string $image): bool
    {
        if (str_contains($image, '{{') || str_contains($image, '$')) {
            return false;
        }

        if (preg_match('/@sha256:[a-f0-9]{64}$/', $image) === 1) {
            return true;
        }

        $last = substr($image, (int) strrpos('/'.$image, '/'));
        $tag = str_contains($last, ':') ? substr($last, (int) strrpos($last, ':') + 1) : '';

        return $tag !== '' && $tag !== 'latest';
    }

    /** The host path a volume mounts, or null for named/anonymous volumes and tmpfs. */
    private static function volumeSource(mixed $volume): ?string
    {
        if (is_array($volume)) {
            $type = $volume['type'] ?? 'volume';
            $source = (string) ($volume['source'] ?? '');

            if ($type === 'tmpfs' || ($type === 'volume' && ($source === '' || preg_match(self::NAMED_VOLUME, $source) === 1))) {
                return null;
            }

            return $source === '' ? (string) $type : $source;
        }

        $volume = (string) $volume;

        if (! str_contains($volume, ':')) {
            return null; // anonymous volume at a container path
        }

        $source = explode(':', $volume, 2)[0];

        return preg_match(self::NAMED_VOLUME, $source) === 1 ? null : $source;
    }
}
