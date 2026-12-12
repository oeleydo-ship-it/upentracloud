<?php

declare(strict_types=1);

namespace App\Domains\Applications\Enums;

enum AppType: string
{
    case Auto = 'auto';
    case Laravel = 'laravel';
    case NextJs = 'nextjs';
    case React = 'react';
    case Node = 'node';
    case Rust = 'rust';
    case Go = 'go';
    case Docker = 'docker';
    case Static = 'static';

    public function label(): string
    {
        return match ($this) {
            self::Auto => 'Detect automatically',
            self::Laravel => 'Laravel',
            self::NextJs => 'Next.js',
            self::React => 'React (static build)',
            self::Node => 'Node.js',
            self::Rust => 'Rust',
            self::Go => 'Go',
            self::Docker => 'Docker',
            self::Static => 'Static site',
        };
    }

    /** Served through a long-running process on a port (blue/green), not by nginx directly. */
    public function isProxied(): bool
    {
        return in_array($this, [self::NextJs, self::Node, self::Rust, self::Go, self::Docker], true);
    }

    /**
     * Rust and Go: compiled with the language's toolchain on the server and run under pm2 behind
     * nginx, or, when the app is set to build with a Dockerfile, as a container (see Application::runsInDocker).
     */
    public function isCompiled(): bool
    {
        return $this->toolchain() !== null;
    }

    /** The toolchain a compiled type builds with: `rust` (rustup and cargo) or `go`. */
    public function toolchain(): ?string
    {
        return match ($this) {
            self::Rust => 'rust',
            self::Go => 'go',
            default => null,
        };
    }

    public function usesNode(): bool
    {
        return in_array($this, [self::NextJs, self::Node, self::React], true);
    }

    /** Proxied apps need ports; Auto may resolve to one, so reserve them too. */
    public function needsPorts(): bool
    {
        return $this === self::Auto || $this->isProxied();
    }
}
