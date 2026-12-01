<?php

declare(strict_types=1);

namespace App\Domains\Applications\Services;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Exceptions\DetectionFailed;

/**
 * Works out the app type from the repository's top-level files (spec §10.1).
 * First match wins; an explicit container setup beats a package.json.
 */
final class ProjectDetector
{
    /**
     * @param  list<string>  $files  top-level file names
     * @param  array<string, mixed>|null  $package  decoded package.json
     *
     * @throws DetectionFailed
     */
    public function detect(array $files, ?array $package): AppType
    {
        $has = fn (string $file) => in_array($file, $files, true);

        if ($has('artisan') && $has('composer.json')) {
            return AppType::Laravel;
        }

        if ($has('docker-compose.yml') || $has('docker-compose.yaml') || $has('compose.yaml') || $has('compose.yml') || $has('Dockerfile')) {
            return AppType::Docker;
        }

        if ($package !== null) {
            if ($this->depends($package, 'next')) {
                return AppType::NextJs;
            }

            $start = (string) ($package['scripts']['start'] ?? '');
            $bundler = $this->depends($package, 'vite') || $this->depends($package, 'react-scripts');
            $startsOwnServer = $start !== '' && ! preg_match('/^\s*(vite|react-scripts)\b/', $start);

            if ($this->depends($package, 'react') && $bundler && ! $startsOwnServer) {
                return AppType::React;
            }

            if ($start !== '') {
                return AppType::Node;
            }
        }

        if ($has('index.html')) {
            return AppType::Static;
        }

        throw new DetectionFailed;
    }

    /**
     * Why a repository can't run as the type the user chose, or null when it can. Next.js and
     * Node apps are started with `<pm> run start` under pm2: without a start script (or, for
     * Next.js, without `next` at all) nothing ever listens on the port and the health check
     * can only time out, so the deploy stops early with the reason instead.
     *
     * @param  list<string>  $files  top-level file names
     * @param  array<string, mixed>|null  $package  decoded package.json
     */
    public function mismatch(AppType $type, array $files, ?array $package): ?string
    {
        if ($type !== AppType::NextJs && $type !== AppType::Node) {
            return null;
        }

        $label = $type->label();
        $start = trim((string) ($package['scripts']['start'] ?? ''));

        $problem = match (true) {
            $package === null => "This app is set to {$label}, but the repository has no package.json.",
            $type === AppType::NextJs && ! $this->depends($package, 'next') => "This app is set to {$label}, but the repository doesn't depend on next.",
            $start === '' => "This app is set to {$label}, but package.json has no \"start\" script, so there's nothing to run.",
            default => null,
        };

        if ($problem === null) {
            return null;
        }

        try {
            $detected = $this->detect($files, $package);
        } catch (DetectionFailed) {
            $detected = null;
        }

        $fix = $detected !== null && $detected !== $type
            ? " It looks like a {$detected->label()} app: change the app type to {$detected->label()} (or Detect automatically) in Settings, then deploy again."
            : ($type === AppType::NextJs
                ? ' Add "start": "next start" to package.json, or change the app type in Settings, then deploy again.'
                : ' Add a "start" script that runs your server on $PORT, or change the app type in Settings, then deploy again.');

        return $problem.$fix;
    }

    /**
     * @param  list<string>  $files
     */
    public function packageManager(array $files): string
    {
        return match (true) {
            in_array('pnpm-lock.yaml', $files, true) => 'pnpm',
            in_array('bun.lockb', $files, true), in_array('bun.lock', $files, true) => 'bun',
            in_array('yarn.lock', $files, true) => 'yarn',
            default => 'npm',
        };
    }

    /**
     * Where a static React build is written.
     *
     * @param  array<string, mixed>  $package
     */
    public function buildDirectory(array $package): string
    {
        return $this->depends($package, 'react-scripts') ? 'build' : 'dist';
    }

    /**
     * @param  array<string, mixed>  $package
     */
    private function depends(array $package, string $name): bool
    {
        return isset($package['dependencies'][$name]) || isset($package['devDependencies'][$name]);
    }
}
