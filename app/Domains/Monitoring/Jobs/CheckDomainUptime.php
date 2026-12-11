<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Jobs;

use App\Domains\Domains\Contracts\DnsResolver;
use App\Domains\Domains\Models\Domain;
use App\Domains\Monitoring\Enums\AlertSeverity;
use App\Domains\Monitoring\Models\Alert;
use App\Domains\Monitoring\Models\UptimeCheck;
use App\Domains\Monitoring\Services\AlertManager;
use App\Domains\Monitoring\Services\UptimeProbe;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * One request to an app's address on its health check path. Down means no answer within
 * TIMEOUT seconds, a connection or certificate error, or a 5xx; any other answer (a 401 for a
 * site behind a login, a 404, a redirect) means the site is up. FAILURES_BEFORE_ALERT failures
 * in a row raise an alert; the first answer afterwards resolves it.
 */
final class CheckDomainUptime implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const TIMEOUT = 10;

    public const FAILURES_BEFORE_ALERT = 2;

    public int $tries = 1;

    public int $timeout = 30;

    public int $uniqueFor = 120;

    public function __construct(public readonly int $domainId) {}

    public function uniqueId(): string
    {
        return (string) $this->domainId;
    }

    public static function fingerprint(Domain $domain): string
    {
        return "uptime:{$domain->id}";
    }

    public function handle(DnsResolver $dns, AlertManager $alerts, UptimeProbe $probe): void
    {
        $domain = Domain::withoutGlobalScopes()->with('application.server')->find($this->domainId);

        if ($domain === null || $domain->verified_at === null) {
            return;
        }

        self::checkNow($domain, $dns, $alerts, $probe);
    }

    /**
     * Runs a live probe for a domain, records the check, updates domain status, and
     * triggers or resolves downtime alerts. Returns the live probe details.
     *
     * @return array{
     *   hostname: string,
     *   up: bool,
     *   statusCode: int|null,
     *   responseMs: int|null,
     *   error: string|null,
     *   resolvedIp: string|null,
     *   protocol: string|null,
     *   url: string|null,
     *   method: string|null,
     *   checkedAt: string
     * }
     */
    public static function checkNow(Domain $domain, DnsResolver $dns, AlertManager $alerts, UptimeProbe $probe): array
    {
        $domain->loadMissing('application.server');
        $result = $probe->probe($domain, $dns);
        $checkedAt = now();

        UptimeCheck::query()->create([
            'domain_id' => $domain->id,
            'application_id' => $domain->application_id,
            'checked_at' => $checkedAt,
            'up' => $result['up'],
            'status_code' => $result['statusCode'],
            'response_ms' => $result['responseMs'],
            'error' => $result['error'],
        ]);

        $failures = $result['up'] ? 0 : min(255, (int) $domain->uptime_failures + 1);
        $wasDown = $domain->uptime_status === 'down';
        $status = match (true) {
            $result['up'] => 'up',
            $failures >= self::FAILURES_BEFORE_ALERT => 'down',
            default => $domain->uptime_status ?? 'up',
        };

        $domain->forceFill([
            'uptime_status' => $status,
            'uptime_checked_at' => $checkedAt,
            'uptime_failures' => $failures,
        ])->save();

        try {
            if ($status === 'down') {
                $alerts->trigger($domain->application->server, self::fingerprint($domain), [
                    'type' => Alert::TYPE_APP_DOWN,
                    'severity' => AlertSeverity::Critical,
                    'title' => "{$domain->hostname} is down",
                    'message' => "{$domain->application->name}: {$result['error']} Checked {$failures} times in a row.",
                ]);
            } elseif ($result['up'] && $wasDown) {
                $alerts->resolve(self::fingerprint($domain));
            }
        } catch (Throwable $e) {
            report($e); // an alert that can't be written never stops the check from being recorded
        }

        return [
            'hostname' => $domain->hostname,
            'up' => $result['up'],
            'statusCode' => $result['statusCode'],
            'responseMs' => $result['responseMs'],
            'error' => $result['error'],
            'resolvedIp' => $result['resolvedIp'],
            'protocol' => $result['protocol'],
            'url' => $result['url'],
            'method' => $result['method'],
            'checkedAt' => $checkedAt->toIso8601String(),
        ];
    }
}
