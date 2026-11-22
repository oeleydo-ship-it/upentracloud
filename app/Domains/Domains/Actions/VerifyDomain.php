<?php

declare(strict_types=1);

namespace App\Domains\Domains\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Domains\Contracts\DnsResolver;
use App\Domains\Domains\Models\Domain;
use App\Domains\Domains\Services\SiteRefresher;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Checks a custom domain's A record points at the app's server, then adds it to the
 * nginx site. (Certificates are requested once the domain serves traffic.)
 */
final class VerifyDomain
{
    /** @var list<callable(Domain): void> run after a domain is verified (certificate request) */
    private array $afterVerified = [];

    public function __construct(
        private readonly DnsResolver $resolver,
        private readonly SiteRefresher $site,
        private readonly AuditLogger $audit,
    ) {}

    /** @param  callable(Domain): void  $callback */
    public function afterVerified(callable $callback): void
    {
        $this->afterVerified[] = $callback;
    }

    /** @throws ValidationException when the A record doesn't point at the server */
    public function handle(Domain $domain): void
    {
        $app = $domain->application;
        $ip = (string) $app->server->ipv4;
        $records = $this->resolver->aRecords($domain->hostname);

        if (! in_array($ip, $records, true)) {
            $found = $records === [] ? "doesn't have an A record yet" : 'points to '.implode(', ', $records);
            $message = "{$domain->hostname} {$found}. Add an A record for {$domain->hostname} pointing to {$ip}, then verify again.";
            $domain->forceFill(['failure_reason' => $message])->save();

            throw ValidationException::withMessages(['hostname' => $message]);
        }

        $domain->forceFill(['verified_at' => now(), 'failure_reason' => null])->save();
        $this->audit->record('domain.verified', $app, ['hostname' => $domain->hostname]);

        try {
            $this->site->refresh($app);
        } catch (Throwable $e) {
            report($e);
            $domain->forceFill(['failure_reason' => "Verified, but the server couldn't be updated yet. It will pick the domain up on the next deploy."])->save();

            return;
        }

        foreach ($this->afterVerified as $callback) {
            $callback($domain);
        }
    }
}
