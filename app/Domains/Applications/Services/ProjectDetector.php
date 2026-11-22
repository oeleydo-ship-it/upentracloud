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
