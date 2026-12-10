<?php

declare(strict_types=1);

namespace App\Domains\Platform\Services;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Models\PlatformSetting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Platform-wide settings controlled by super admins. Values are cached forever
 * and written through on every change, so a change applies on the next request.
 */
final class PlatformSettings
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function get(PlatformSettingKey $key): mixed
    {
        // Wrap in an array so a stored `false`/`null` is still a cache hit.
        $cached = Cache::rememberForever(self::cacheKey($key), function () use ($key): array {
            $row = PlatformSetting::query()->find($key->value);

            return ['value' => $row !== null ? $row->value : $key->default()];
        });

        return $cached['value'];
    }

    public function set(PlatformSettingKey $key, mixed $value, User $by): void
    {
        $before = $this->get($key);

        PlatformSetting::query()->updateOrCreate(
            ['key' => $key->value],
            ['value' => $value, 'updated_by' => $by->id],
        );

        // Write-through (not forget): a reader that loaded the old row before this write
        // can't then re-cache the stale value forever.
        Cache::forever(self::cacheKey($key), ['value' => $value]);

        if ($before !== $value) {
            $this->audit->recordPlatform('platform.setting_changed', null, [$key->value => [$before, $value]]);
        }
    }

    /**
     * A value the platform writes itself (a sync's status, say), not a super admin's change:
     * no user and no audit entry.
     */
    public function record(PlatformSettingKey $key, mixed $value): void
    {
        PlatformSetting::query()->updateOrCreate(['key' => $key->value], ['value' => $value, 'updated_by' => null]);

        Cache::forever(self::cacheKey($key), ['value' => $value]);
    }

    /**
     * @return array{managed: bool, ownProvider: bool, byo: bool}
     */
    public function serverModes(): array
    {
        return [
            'managed' => (bool) $this->get(PlatformSettingKey::ManagedServersEnabled),
            'ownProvider' => (bool) $this->get(PlatformSettingKey::OwnProviderServersEnabled),
            'byo' => (bool) $this->get(PlatformSettingKey::ByoServersEnabled),
        ];
    }

    public static function cacheKey(PlatformSettingKey $key): string
    {
        return 'platform_settings:'.$key->value;
    }
}
