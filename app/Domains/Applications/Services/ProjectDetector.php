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

        // A Rust or Go server may carry a package.json for its front-end assets; the manifest says what runs.
        if ($has('Cargo.toml')) {
            return AppType::Rust;
        }

        if ($has('go.mod')) {
            return AppType::Go;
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
     * Node apps are started with `<pm> run start` under pm2 (unless the app has its own start
     * command): without a start script (or, for Next.js, without `next` at all) nothing ever
     * listens on the port and the health check can only time out, so the deploy stops early
     * with the reason instead. Rust and Go built on the server need their Cargo.toml or go.mod;
     * built with Docker, the Dockerfile is checked when it builds (it may be in a sub-folder).
     *
     * @param  list<string>  $files  top-level file names
     * @param  array<string, mixed>|null  $package  decoded package.json
     */
    public function mismatch(AppType $type, array $files, ?array $package, bool $hasStartCommand = false, bool $buildsWithDocker = false): ?string
    {
        $label = $type->label();

        $problem = match (true) {
            $type === AppType::NextJs, $type === AppType::Node => $this->nodeProblem($type, $package, $hasStartCommand),
            $buildsWithDocker => null,
            $type === AppType::Rust => in_array('Cargo.toml', $files, true) ? null : "This app is set to {$label}, but the repository has no Cargo.toml.",
            $type === AppType::Go => in_array('go.mod', $files, true) ? null : "This app is set to {$label}, but the repository has no go.mod.",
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
            : match ($type) {
                AppType::NextJs => ' Add "start": "next start" to package.json, or change the app type in Settings, then deploy again.',
                AppType::Node => ' Add a "start" script that runs your server on $PORT, set a Start command in Settings, or change the app type in Settings, then deploy again.',
                default => ' Push the project with its '.($type === AppType::Rust ? 'Cargo.toml' : 'go.mod').' at the top of the repository, build it with a Dockerfile in Settings, or change the app type, then deploy again.',
            };

        return $problem.$fix;
    }

    /**
     * @param  array<string, mixed>|null  $package
     */
    private function nodeProblem(AppType $type, ?array $package, bool $hasStartCommand): ?string
    {
        $label = $type->label();
        $start = trim((string) ($package['scripts']['start'] ?? ''));

        return match (true) {
            $package === null => "This app is set to {$label}, but the repository has no package.json.",
            $type === AppType::NextJs && ! $this->depends($package, 'next') => "This app is set to {$label}, but the repository doesn't depend on next.",
            $start === '' && ! $hasStartCommand => "This app is set to {$label}, but package.json has no \"start\" script, so there's nothing to run.",
            default => null,
        };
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
