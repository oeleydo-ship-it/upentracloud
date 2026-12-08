<?php

declare(strict_types=1);

namespace App\Domains\BuildBoost\Services;

use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Servers\Models\Server;
use InvalidArgumentException;

/** Where a build machine runs: near the customer's server, so the archive moves quickly. */
final class BoostRegion
{
    /** Provider region slug => continent. */
    private const CONTINENTS = [
        'digitalocean' => [
            'nyc1' => 'na', 'nyc2' => 'na', 'nyc3' => 'na', 'tor1' => 'na', 'sfo1' => 'na', 'sfo2' => 'na', 'sfo3' => 'na', 'atl1' => 'na',
            'ams2' => 'eu', 'ams3' => 'eu', 'fra1' => 'eu', 'lon1' => 'eu',
            'sgp1' => 'asia', 'blr1' => 'asia',
            'syd1' => 'oceania',
        ],
        'hetzner' => ['nbg1' => 'eu', 'fsn1' => 'eu', 'hel1' => 'eu', 'ash' => 'na', 'hil' => 'na', 'sin' => 'asia'],
        'contabo' => [
            'EU' => 'eu', 'UK' => 'eu', 'US-central' => 'na', 'US-east' => 'na', 'US-west' => 'na',
            'SIN' => 'asia', 'JPN' => 'asia', 'IND' => 'asia', 'AUS' => 'oceania',
        ],
    ];

    /** The boost provider's region for each continent. */
    private const NEAREST = [
        'digitalocean' => ['eu' => 'fra1', 'na' => 'nyc3', 'asia' => 'sgp1', 'oceania' => 'syd1'],
        'hetzner' => ['eu' => 'fsn1', 'na' => 'ash', 'asia' => 'sin', 'oceania' => 'sin'],
        'fake' => ['eu' => 'fake-1', 'na' => 'fake-1', 'asia' => 'fake-1', 'oceania' => 'fake-1'],
    ];

    public function __construct(private readonly PlatformSettings $settings) {}

    public function for(Server $server, ProviderType $boost): string
    {
        $nearest = self::NEAREST[$boost->value] ?? throw new InvalidArgumentException("Build boost doesn't run on {$boost->label()}.");
        if ($server->provider_type === $boost && $server->region !== null) {
            return $server->region;
        }

        $continent = $server->provider_type !== null && $server->region !== null
            ? (self::CONTINENTS[$server->provider_type->value][$server->region] ?? null)
            : null;

        if ($continent !== null) {
            return $nearest[$continent];
        }

        $default = $this->settings->get(PlatformSettingKey::DefaultManagedRegion);
        if ($this->settings->get(PlatformSettingKey::DefaultManagedProvider) === $boost->value && is_string($default) && $default !== '') {
            return $default;
        }

        return $nearest['eu'];
    }
}
