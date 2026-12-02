<?php

declare(strict_types=1);

namespace App\Domains\Platform\Services;

use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The platform logo a super admin uploads in Admin > Settings. It is shown in the sidebar
 * and on the sign-in pages in place of the Upentra mark. Like the favicon it lives on the
 * public disk under branding/ with a fresh name per upload, so browsers never cache a stale one.
 */
final class Logo
{
    public function __construct(private readonly PlatformSettings $settings) {}

    /** Path on the public disk, or null when the Upentra mark is in use. */
    public function path(): ?string
    {
        $path = $this->settings->get(PlatformSettingKey::Logo);

        return is_string($path) && $path !== '' ? $path : null;
    }

    /** Root-relative URL of the logo, or null for the default mark. */
    public function url(): ?string
    {
        try {
            $path = $this->path();
        } catch (Throwable) {
            return null; // No database or cache yet (fresh install).
        }

        if ($path === null) {
            return null;
        }

        $url = Storage::disk('public')->url($path);

        return parse_url($url, PHP_URL_PATH) ?: $url;
    }

    public function store(UploadedFile $file, User $by): string
    {
        $extension = strtolower($file->getClientOriginalExtension());
        $name = 'logo-'.Str::lower(Str::random(12)).'.'.$extension;
        $path = $file->storeAs(Favicon::DIRECTORY, $name, 'public');

        if ($path === false) {
            throw new RuntimeException('The logo could not be saved.');
        }

        $previous = $this->path();
        $this->settings->set(PlatformSettingKey::Logo, $path, $by);
        $this->deleteFile($previous);

        return $path;
    }

    public function reset(User $by): void
    {
        $previous = $this->path();
        $this->settings->set(PlatformSettingKey::Logo, '', $by); // the column is NOT NULL
        $this->deleteFile($previous);
    }

    private function deleteFile(?string $path): void
    {
        if ($path !== null && str_starts_with($path, Favicon::DIRECTORY.'/')) {
            Storage::disk('public')->delete($path);
        }
    }
}
