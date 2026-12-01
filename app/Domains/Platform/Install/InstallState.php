<?php

declare(strict_types=1);

namespace App\Domains\Platform\Install;

use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Models\PlatformSetting;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Whether Upentra has been through its first-run setup. An install counts as done once
 * the marker file exists, the `install.completed_at` setting exists, or any super admin
 * exists (installs made before the wizard). Once true it is remembered in the marker
 * file, so a cache clear or a database hiccup never reopens /install.
 */
final class InstallState
{
    private ?bool $installed = null;

    public function isInstalled(): bool
    {
        if ((bool) config('install.assume_installed')) {
            return true;
        }

        if ($this->installed === true) {
            return true;
        }

        if ($this->markerExists()) {
            return $this->installed = true;
        }

        if ((bool) config('install.needs_environment')) {
            return false; // No .env yet, so no database to ask.
        }

        try {
            $done = PlatformSetting::query()->whereKey(PlatformSettingKey::InstallCompletedAt->value)->exists()
                || User::query()->where('is_super_admin', true)->exists();
        } catch (Throwable) {
            // No database yet (fresh cPanel upload) or tables not migrated.
            return false;
        }

        if ($done) {
            $this->markInstalled();
        }

        return $this->installed = $done;
    }

    public function markInstalled(): void
    {
        $this->installed = true;

        Storage::disk('local')->put((string) config('install.marker'), (string) json_encode([
            'installed_at' => now()->toIso8601String(),
        ]));
    }

    private function markerExists(): bool
    {
        try {
            return Storage::disk('local')->exists((string) config('install.marker'));
        } catch (Throwable) {
            return false;
        }
    }
}
