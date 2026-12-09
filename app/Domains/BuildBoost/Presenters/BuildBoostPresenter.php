<?php

declare(strict_types=1);

namespace App\Domains\BuildBoost\Presenters;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Billing\Models\UsageRecord;
use App\Domains\BuildBoost\Enums\BoostSize;
use App\Domains\BuildBoost\Models\BuildMachine;
use App\Domains\BuildBoost\Services\BoostedBuild;
use App\Domains\BuildBoost\Services\BoostEligibility;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Deployments\Pipeline\DeploymentContext;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Teams\Models\Team;

/** What the app and billing pages show about Build boost. */
final class BuildBoostPresenter
{
    /** A retry's estimate assumes a typical five-minute build. */
    public const ESTIMATE_MINUTES = 5;

    public function __construct(
        private readonly PlatformSettings $settings,
        private readonly BoostEligibility $eligibility,
    ) {}

    /**
     * The app's setting, each size's price and why it can't be used (null when it can).
     *
     * @return array{setting: string|null, sizes: list<array{value: string, label: string, price: string, reason: string|null}>, freeMinutesLeft: int}
     */
    public function forApp(Application $app): array
    {
        $type = $app->effectiveType() ?? $app->type;

        return [
            'setting' => $app->build_boost?->value,
            'sizes' => array_map(fn (BoostSize $size) => [
                'value' => $size->value,
                'label' => $size->label(),
                'price' => $this->price($size),
                'reason' => $this->eligibility->reason($app, $size, $type === AppType::Auto ? null : $type),
            ], BoostSize::cases()),
            'freeMinutesLeft' => $this->eligibility->freeMinutesLeft(Team::query()->findOrFail($app->team_id)),
        ];
    }

    /**
     * The machine a deploy built on, for its row: "Built on Boost 8 GB · 6 min · $0.06".
     * The cost is at list price; free minutes are taken off on the bill.
     *
     * @return array{size: string, minutes: int, cost: string|null, outcome: string|null}|null
     */
    public function machine(?BuildMachine $machine): ?array
    {
        if ($machine === null) {
            return null;
        }

        $minutes = $machine->minutesUsed();

        return [
            'size' => $machine->size->label(),
            'minutes' => $minutes,
            'cost' => $machine->outcome?->charged() === true ? self::dollars($minutes * $machine->price_units_per_minute) : null,
            'outcome' => $machine->outcome?->value,
        ];
    }

    /**
     * After a Node build ran out of memory: the size to retry on (8 GB when the deploy
     * wasn't boosted, the next size up when it was) and a five-minute estimate.
     *
     * @return array{size: string, estimate: string, reason: string|null}|null
     */
    public function retry(Application $app, Deployment $deployment): ?array
    {
        $reason = (string) $deployment->failure_reason;
        $type = $app->effectiveType() ?? $app->type;
        if ($deployment->status !== DeploymentStatus::Failed || ! $type->usesNode()
            || (! str_contains($reason, DeploymentContext::OUT_OF_MEMORY) && ! str_contains($reason, BoostedBuild::OUT_OF_MEMORY))) {
            return null;
        }

        $size = $deployment->build_boost === null ? BoostSize::Gb8 : $deployment->build_boost->bigger();
        if ($size === null) {
            return null;
        }

        $units = (int) round((float) $this->price($size) * UsageRecord::UNITS_PER_DOLLAR) * self::ESTIMATE_MINUTES;

        return [
            'size' => $size->value,
            'estimate' => self::dollars($units),
            'reason' => $this->eligibility->reason($app, $size, $type === AppType::Auto ? null : $type),
        ];
    }

    public function price(BoostSize $size): string
    {
        return (string) $this->settings->get($size->priceSetting());
    }

    private static function dollars(int $units): string
    {
        return '$'.number_format($units / UsageRecord::UNITS_PER_DOLLAR, 2, '.', '');
    }
}
