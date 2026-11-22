<?php

declare(strict_types=1);

namespace App\Domains\Marketplace\Services;

use App\Domains\Marketplace\Models\Template;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Checks a marketplace template is safe to run on a customer's server. Templates are
 * written by super admins, but they run as root-equivalent containers next to the
 * customer's other apps, so anything that reaches the host is refused: privileged
 * modes, host namespaces, host paths, extra published ports, unpinned images.
 * Every message is shown to the admin as-is.
 */
final class ComposeValidator
{
    /** Service keys that reach the host or pull in files from it. */
    private const FORBIDDEN_SERVICE_KEYS = [
        'privileged', 'network_mode', 'pid', 'ipc', 'cap_add', 'devices', 'security_opt',
        'userns_mode', 'build', 'env_file', 'extends', 'volumes_from', 'cgroup_parent', 'sysctls',
    ];

    private const ALLOWED_TOP_LEVEL = ['services', 'volumes', 'networks'];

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

        $ports = [];

        foreach ($parsed['services'] as $name => $service) {
            if (! is_array($service)) {
                $errors[] = "Service {$name} is empty.";

                continue;
            }

            foreach (self::FORBIDDEN_SERVICE_KEYS as $key) {
                if (array_key_exists($key, $service)) {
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

            foreach ((array) ($service['ports'] ?? []) as $port) {
                $ports[] = is_array($port) ? json_encode($port) : (string) $port;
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
