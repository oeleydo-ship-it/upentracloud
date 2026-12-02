<?php

declare(strict_types=1);

namespace App\Domains\Servers\Services;

use App\Domains\Servers\Models\Server;
use App\Domains\Shared\Support\Shell;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Exceptions\SshException;

/**
 * Reads a server's live memory over SSH (/proc/meminfo), and adds a swap file the way
 * provisioning does when a box has none. Free memory here is MemAvailable plus free swap:
 * what a new docker pull or build can still use before the kernel starts killing things.
 */
final class MemoryProbe
{
    /** Below this, a server is out of memory: installs don't start and the team is warned. */
    public const CRITICAL_MB = 256;

    /** An image pull or build needs at least this much room; below it the team is warned. */
    public const BUILD_HEADROOM_MB = 768;

    private const READ = "grep -E '^(MemTotal|MemAvailable|SwapTotal|SwapFree):' /proc/meminfo";

    public function __construct(private readonly SshService $ssh) {}

    /**
     * Sizes in MB; null when the output couldn't be read.
     *
     * @return array{total: int, available: int, swapTotal: int, swapFree: int, free: int}|null
     *
     * @throws SshException
     */
    public function read(Server $server, bool $restartAgent = false, int $timeout = 20): ?array
    {
        // A box that was short of memory may have had its agent's timer stall; kick it.
        $command = $restartAgent
            ? 'systemctl is-active --quiet upentra-agent.timer 2>/dev/null || systemctl restart upentra-agent.timer >/dev/null 2>&1 || true; '.self::READ
            : self::READ;

        $result = $this->ssh->execute($server, $command, timeout: $timeout);

        return self::parse($result->output);
    }

    /**
     * @return array{total: int, available: int, swapTotal: int, swapFree: int, free: int}|null
     */
    public static function parse(string $output): ?array
    {
        $kb = [];

        foreach (['MemTotal', 'MemAvailable', 'SwapTotal', 'SwapFree'] as $key) {
            if (preg_match('/^'.$key.':\s+(\d+)\s*kB/m', $output, $m) !== 1) {
                return null;
            }
            $kb[$key] = intdiv((int) $m[1], 1024);
        }

        return [
            'total' => $kb['MemTotal'],
            'available' => $kb['MemAvailable'],
            'swapTotal' => $kb['SwapTotal'],
            'swapFree' => $kb['SwapFree'],
            'free' => $kb['MemAvailable'] + $kb['SwapFree'],
        ];
    }

    /**
     * Add a swap file when the server has none and its disk has room (same rule as provisioning:
     * 1 GB, or 2 GB with more than 8 GB free). Returns whether swap is on afterwards.
     *
     * @throws SshException
     */
    public function addSwap(Server $server): bool
    {
        $script = <<<'BASH'
set -e
if [ "$(swapon --show | wc -l)" -gt 0 ]; then echo '::swap:: exists'; exit 0; fi
[ -f /swapfile ] && { swapon /swapfile && echo '::swap:: added'; exit 0; }
AVAIL=$(df -BM --output=avail / | tail -1 | tr -dc '0-9')
[ "${AVAIL:-0}" -gt 3072 ] || { echo '::swap:: no-disk'; exit 0; }
SIZE=1G; [ "$AVAIL" -gt 8192 ] && SIZE=2G
fallocate -l "$SIZE" /swapfile || dd if=/dev/zero of=/swapfile bs=1M count=1024 status=none
chmod 600 /swapfile && mkswap /swapfile >/dev/null && swapon /swapfile
grep -q '/swapfile' /etc/fstab || echo '/swapfile none swap sw 0 0' >> /etc/fstab
echo '::swap:: added'
BASH;

        $result = $this->ssh->execute($server, 'bash -c '.Shell::quote($script), timeout: 180);

        return $result->successful() && preg_match('/::swap:: (added|exists)/', $result->output) === 1;
    }

    public static function mb(int $megabytes): string
    {
        return $megabytes >= 1024 ? round($megabytes / 1024, 1).' GB' : "{$megabytes} MB";
    }
}
