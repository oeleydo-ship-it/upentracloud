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
            self::Docker => 'Docker',
            self::Static => 'Static site',
        };
    }

    /** Served through a long-running process on a port (blue/green), not by nginx directly. */
    public function isProxied(): bool
    {
        return in_array($this, [self::NextJs, self::Node, self::Docker], true);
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
