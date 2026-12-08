<?php

declare(strict_types=1);

namespace App\Domains\BuildBoost\Services;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Billing\Contracts\BillingGateway;
use App\Domains\Billing\Models\UsageRecord;
use App\Domains\Billing\Services\TeamPlan;
use App\Domains\BuildBoost\Enums\BoostSize;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Repositories\ProviderAccountRepository;
use App\Domains\Teams\Models\Team;
use LogicException;

/** Whether an app may build on a boost machine, and if not, the one reason to show. */
final class BoostEligibility
{
    /** Ubuntu releases a build machine can be created with, matching the server's. */
    public const UBUNTU_RELEASES = ['22.04', '24.04'];

    public function __construct(
        private readonly PlatformSettings $settings,
        private readonly ArtifactStore $artifacts,
        private readonly ProviderAccountRepository $accounts,
        private readonly BillingGateway $billing,
    ) {}

    /** Null when boost may run; otherwise the first reason that applies. $type overrides the app's (known after cloning). */
    public function reason(Application $app, BoostSize $size, ?AppType $type = null): ?string
    {
        if (! $this->available()) {
            return "Build boost isn't available right now.";
        }

        $team = $app->team ?? throw new LogicException('An app always belongs to a team.');
        if (! TeamPlan::for($team)->build_boost) {
            return 'Not included in your plan';
        }

        $type ??= $app->detected_type ?? $app->type;
        if ($type !== AppType::Auto && ! $type->usesNode()) {
            return 'Build boost only builds Node apps.';
        }

        $server = $app->server;
        if (in_array($server->arch, ['aarch64', 'arm64'], true)) {
            return "Build boost isn't available for ARM servers yet.";
        }

        if ($server->os_version === null || $server->arch === null) {
            return "Build boost needs the server's OS version. Deploy once without it first.";
        }

        if (! in_array($server->os_version, self::UBUNTU_RELEASES, true)) {
            return 'Build boost needs Ubuntu 22.04 or 24.04 on the server.';
        }

        if (! $this->billing->hasPaymentMethod($team) && $this->freeMinutesLeft($team) === 0) {
            return "You've used this month's free Build boost minutes. Subscribe to keep using it.";
        }

        return null;
    }

    /** The platform side: switch on, a usable provider with a platform account, and the bucket. */
    public function available(): bool
    {
        $provider = $this->provider();

        return (bool) $this->settings->get(PlatformSettingKey::BuildBoostEnabled)
            && $provider !== null
            && $this->accounts->platformFor($provider) !== null
            && $this->artifacts->configured();
    }

    /** The provider build machines run on; never Contabo (monthly billing). */
    public function provider(): ?ProviderType
    {
        $provider = ProviderType::tryFrom((string) $this->settings->get(PlatformSettingKey::BuildBoostProvider));

        return in_array($provider, [ProviderType::DigitalOcean, ProviderType::Hetzner, ProviderType::Fake], true) ? $provider : null;
    }

    /** The plan's free minutes minus boost minutes already used in $period (YYYY-MM, default this UTC month). */
    public function freeMinutesLeft(Team $team, ?string $period = null): int
    {
        $used = (int) UsageRecord::withoutTeamScope()
            ->where('team_id', $team->id)->where('kind', UsageRecord::BUILD_BOOST)->where('period', $period ?? now()->utc()->format('Y-m'))
            ->sum('quantity');

        return max(0, TeamPlan::for($team)->build_boost_free_minutes - $used);
    }
}
