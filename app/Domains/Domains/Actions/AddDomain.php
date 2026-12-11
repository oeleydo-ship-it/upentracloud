<?php

declare(strict_types=1);

namespace App\Domains\Domains\Actions;

use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Billing\Services\PlanLimitGuard;
use App\Domains\Deployments\Scripts\NginxSite;
use App\Domains\Domains\Models\Domain;
use App\Domains\Domains\Services\CloudflareConfig;
use App\Domains\Teams\Models\Team;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Connects a customer's domain to an app. It serves traffic once VerifyDomain sees its
 * A record pointing at the server. Authorization: ApplicationPolicy::manageDomains.
 */
final class AddDomain
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @throws ValidationException */
    public function handle(Application $app, string $hostname): Domain
    {
        $hostname = self::normalize($hostname);
        $this->validate($app, $hostname);

        $domain = DB::transaction(function () use ($app, $hostname): Domain {
            app(PlanLimitGuard::class)->ensure(Team::query()->findOrFail($app->team_id), 'domains');

            $existing = Domain::withoutTeamScope()->where('hostname', $hostname)->lockForUpdate()->first();

            if ($existing !== null && $existing->application_id === $app->id) {
                throw ValidationException::withMessages(['hostname' => 'This app already has that domain.']);
            }

            // One custom domain per app (the free platform address doesn't count): remove it to
            // connect a different one.
            if (Domain::withoutTeamScope()->where('application_id', $app->id)->where('kind', 'custom')->lockForUpdate()->count() >= (int) config('domains.max_per_app')) {
                throw ValidationException::withMessages(['hostname' => 'This app already has a custom domain. Remove it to connect a different one.']);
            }

            // Only a verified domain is exclusive. An unverified claim proves nothing (anyone can
            // type a hostname), so the next claim replaces it; its app never served it.
            if ($existing !== null && $existing->verified_at !== null) {
                throw ValidationException::withMessages(['hostname' => 'This domain is already connected to an app.']);
            }

            if ($existing !== null) {
                $existing->delete();
                $this->audit->record('domain.claim_replaced', $app, ['hostname' => $hostname], team: Team::query()->find($existing->team_id));
            }

            $domain = new Domain(['team_id' => $app->team_id, 'application_id' => $app->id, 'hostname' => $hostname, 'kind' => 'custom']);
            $domain->save();

            return $domain;
        });

        $this->audit->record('domain.added', $app, ['hostname' => $hostname]);

        return $domain;
    }

    public static function normalize(string $hostname): string
    {
        return rtrim(strtolower(trim($hostname)), '.');
    }

    /** @throws ValidationException */
    private function validate(Application $app, string $hostname): void
    {
        $reserved = array_filter([(string) config('domains.platform_domain'), app(CloudflareConfig::class)->baseDomain(), (string) config('deployments.internal_domain')]);

        $error = match (true) {
            strlen($hostname) > 253 || preg_match(NginxSite::HOSTNAME, $hostname) !== 1 => 'Enter a domain name like shop.example.com.',
            collect($reserved)->contains(fn (string $zone) => $hostname === $zone || str_ends_with($hostname, ".{$zone}")) => 'That address belongs to Upentra. Use your own domain.',
            default => null,
        };

        if ($error !== null) {
            throw ValidationException::withMessages(['hostname' => $error]);
        }
    }
}
