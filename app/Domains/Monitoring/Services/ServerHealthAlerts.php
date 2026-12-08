<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Services;

use App\Domains\Monitoring\Enums\AlertSeverity;
use App\Domains\Monitoring\Models\Alert;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Services\MemoryProbe;
use Throwable;

/**
 * The alerts that tell a team their server is short of memory or busy and not answering.
 * They go through AlertManager, so each opens once (in-app notice, plus email and other
 * channels subscribed to alerts) and repeats only bump the open alert.
 */
final class ServerHealthAlerts
{
    public function __construct(private readonly AlertManager $alerts) {}

    public static function memoryKey(Server $server): string
    {
        return "memory:{$server->id}";
    }

    public static function unresponsiveKey(Server $server): string
    {
        return "unresponsive:{$server->id}";
    }

    /**
     * @param  array{total: int, available: int, swapTotal: int, swapFree: int, free: int}  $memory
     */
    public function lowMemory(Server $server, array $memory, string $context): void
    {
        $critical = $memory['free'] < MemoryProbe::CRITICAL_MB;

        $this->safely(fn () => $this->alerts->trigger($server, self::memoryKey($server), [
            'type' => Alert::TYPE_MEMORY,
            'severity' => $critical ? AlertSeverity::Critical : AlertSeverity::Warning,
            'title' => "{$server->name} is ".($critical ? 'out of' : 'low on').' memory',
            'message' => sprintf(
                '%s Free: %s of %s RAM%s. Stop apps you don\'t need, add swap, or resize the server.',
                $context,
                MemoryProbe::mb($memory['available']),
                MemoryProbe::mb($memory['total']),
                $memory['swapTotal'] > 0 ? ', '.MemoryProbe::mb($memory['swapFree']).' swap' : ', no swap',
            ),
            'value' => (float) $memory['free'],
        ]));
    }

    public function memoryRecovered(Server $server): void
    {
        $this->safely(fn () => $this->alerts->resolve(self::memoryKey($server)));
    }

    public function unresponsive(Server $server, string $message): void
    {
        $this->safely(fn () => $this->alerts->trigger($server, self::unresponsiveKey($server), [
            'type' => Alert::TYPE_UNRESPONSIVE,
            'severity' => AlertSeverity::Warning,
            'title' => "{$server->name} isn't responding",
            'message' => $message,
        ]));
    }

    public function responsive(Server $server): void
    {
        $this->safely(fn () => $this->alerts->resolve(self::unresponsiveKey($server)));
    }

    public static function sshKey(Server $server): string
    {
        return "ssh:{$server->id}";
    }

    /** The server is up but Upentra can't open SSH to it, so deploys, the terminal and files fail. */
    public function sshUnreachable(Server $server, string $reason): void
    {
        $this->safely(fn () => $this->alerts->trigger($server, self::sshKey($server), [
            'type' => Alert::TYPE_SSH_UNREACHABLE,
            'severity' => AlertSeverity::Critical,
            'title' => "Upentra can't reach {$server->name} over SSH",
            'message' => "{$reason} Deploys, the terminal and files won't work until it answers.",
        ]));
    }

    public function sshReachable(Server $server): void
    {
        $this->safely(fn () => $this->alerts->resolve(self::sshKey($server)));
    }

    /** An alert that can't be written must never change what happens to the server or deploy. */
    private function safely(callable $fn): void
    {
        try {
            $fn();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
