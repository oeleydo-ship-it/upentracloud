<?php

declare(strict_types=1);

namespace App\Domains\Domains\Services;

use App\Domains\Applications\Models\Application;
use App\Domains\Domains\Models\Domain;
use Illuminate\Database\Eloquent\Builder;

/**
 * "Disable Upentra Preview URL": an app's free platform address can be switched off once
 * it has a verified custom domain with HTTPS. The flag only takes effect while that is
 * still true, so an app whose custom domain loses its certificate or verification gets
 * its free address back instead of becoming unreachable.
 */
final class PreviewUrl
{
    /** Certificate states that mean the custom domain answers over HTTPS. */
    public const HTTPS_STATES = ['issued', 'cloudflare'];

    /** Whether the free address is switched off right now. */
    public static function hidden(Application $app): bool
    {
        return (bool) $app->preview_url_disabled && self::liveCustomDomain($app) !== null;
    }

    /** Why the toggle can't be turned on, or null when it can. */
    public static function reason(Application $app): ?string
    {
        if (self::liveCustomDomain($app) !== null) {
            return null;
        }

        $custom = Domain::withoutTeamScope()->where('application_id', $app->id)->where('kind', 'custom')->first();

        return match (true) {
            $custom === null => 'Connect your own domain first, so the app stays reachable.',
            $custom->verified_at === null => "Verify {$custom->hostname} first, so the app stays reachable.",
            default => "Wait until {$custom->hostname} has HTTPS, so the app stays reachable.",
        };
    }

    public static function liveCustomDomain(Application $app): ?Domain
    {
        return Domain::withoutTeamScope()
            ->where('application_id', $app->id)
            ->where('kind', 'custom')
            ->whereNotNull('verified_at')
            ->whereIn('certificate_status', self::HTTPS_STATES)
            ->orderBy('id')
            ->first();
    }

    /**
     * Narrows a domains query to the hostnames that serve the app: everything, or everything
     * but the free address while it is switched off.
     *
     * @template T of Builder<Domain>
     *
     * @param  T  $query
     * @return T
     */
    public static function served(Builder $query, Application $app): Builder
    {
        return self::hidden($app) ? $query->where('kind', '!=', 'platform') : $query;
    }

    /**
     * The same rule as hidden() in SQL, for queries across many apps: leaves out every
     * free address that is switched off right now.
     *
     * @template T of Builder<Domain>
     *
     * @param  T  $domains
     * @return T
     */
    public static function withoutHidden(Builder $domains): Builder
    {
        return $domains->whereNot(fn (Builder $q) => $q
            ->where('domains.kind', 'platform')
            ->whereHas('application', fn (Builder $app) => $app->where('preview_url_disabled', true))
            ->whereExists(fn ($custom) => $custom->selectRaw('1')->from('domains as live_custom')
                ->whereColumn('live_custom.application_id', 'domains.application_id')
                ->where('live_custom.kind', 'custom')
                ->whereNotNull('live_custom.verified_at')
                ->whereIn('live_custom.certificate_status', self::HTTPS_STATES)));
    }
}
