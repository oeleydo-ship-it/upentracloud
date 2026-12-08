<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Jobs;

use App\Domains\Domains\Contracts\DnsResolver;
use App\Domains\Domains\Models\Domain;
use App\Domains\Monitoring\Enums\AlertSeverity;
use App\Domains\Monitoring\Models\Alert;
use App\Domains\Monitoring\Models\UptimeCheck;
use App\Domains\Monitoring\Services\AlertManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;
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

    public function handle(DnsResolver $dns, AlertManager $alerts): void
    {
        $domain = Domain::withoutGlobalScopes()->with('application.server')->find($this->domainId);

        if ($domain === null || $domain->verified_at === null) {
            return;
        }

        [$up, $code, $ms, $error] = $this->probe($domain, $dns);

        UptimeCheck::query()->create([
            'domain_id' => $domain->id,
            'application_id' => $domain->application_id,
            'checked_at' => now(),
            'up' => $up,
            'status_code' => $code,
            'response_ms' => $ms,
            'error' => $error,
        ]);

        $failures = $up ? 0 : min(255, (int) $domain->uptime_failures + 1);
        $wasDown = $domain->uptime_status === 'down';
        $status = match (true) {
            $up => 'up',
            $failures >= self::FAILURES_BEFORE_ALERT => 'down',
            default => $domain->uptime_status ?? 'up',
        };

        $domain->forceFill(['uptime_status' => $status, 'uptime_checked_at' => now(), 'uptime_failures' => $failures])->save();

        try {
            if ($status === 'down') {
                $alerts->trigger($domain->application->server, self::fingerprint($domain), [
                    'type' => Alert::TYPE_APP_DOWN,
                    'severity' => AlertSeverity::Critical,
                    'title' => "{$domain->hostname} is down",
                    'message' => "{$domain->application->name}: {$error} Checked {$failures} times in a row.",
                ]);
            } elseif ($up && $wasDown) {
                $alerts->resolve(self::fingerprint($domain));
            }
        } catch (Throwable $e) {
            report($e); // an alert that can't be written never stops the check from being recorded
        }
    }

    /** @return array{0: bool, 1: int|null, 2: int|null, 3: string|null} up, status code, response time (ms), why it's down */
    private function probe(Domain $domain, DnsResolver $dns): array
    {
        $host = $domain->hostname;
        $ips = $dns->aRecords($host);

        if ($ips === []) {
            return [false, null, null, "{$host} doesn't resolve to an address."];
        }

        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return [false, null, null, "{$host} points to a private or reserved address."];
            }
        }

        $https = in_array($domain->certificate_status, ['issued', 'cloudflare'], true);
        $path = '/'.ltrim($domain->application->health_check_path, '/');
        $url = ($https ? 'https://' : 'http://').$host.$path;
        $started = hrtime(true);

        try {
            $response = Http::timeout(self::TIMEOUT)
                ->connectTimeout(self::TIMEOUT)
                ->withoutRedirecting()
                ->withUserAgent('UpentraUptime/1.0')
                // Connect to the address just checked, so DNS can't point the request elsewhere.
                ->withOptions(['curl' => [CURLOPT_RESOLVE => ["{$host}:".($https ? 443 : 80).":{$ips[0]}"]]])
                ->get($url);
        } catch (ConnectionException $e) {
            return [false, null, null, self::connectionError($e->getMessage())];
        }

        $ms = (int) round((hrtime(true) - $started) / 1_000_000);
        $code = $response->status();

        return $code >= 500
            ? [false, $code, $ms, "Returned HTTP {$code}."]
            : [true, $code, $ms, null];
    }

    private static function connectionError(string $message): string
    {
        return match (true) {
            preg_match('/timed? ?out|error 28\b/i', $message) === 1 => 'No answer within '.self::TIMEOUT.' seconds.',
            preg_match('/SSL|certificate|TLS|error (35|51|58|60)\b/i', $message) === 1 => 'Certificate or TLS error.',
            preg_match('/refused|error 7\b/i', $message) === 1 => 'The connection was refused.',
            default => "Couldn't connect.",
        };
    }
}
