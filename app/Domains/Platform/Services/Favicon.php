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
 * The browser-tab icon a super admin uploads in Admin > Settings. The file lives on the
 * public disk under branding/ with a fresh name per upload, so browsers never show a
 * stale cached icon. With none set, pages use the Upentra mark in public/.
 */
final class Favicon
{
    public const DIRECTORY = 'branding';

    public function __construct(private readonly PlatformSettings $settings) {}

    /** Path on the public disk, or null when the default icon is in use. */
    public function path(): ?string
    {
        $path = $this->settings->get(PlatformSettingKey::Favicon);

        return is_string($path) && $path !== '' ? $path : null;
    }

    /**
     * Root-relative URL of the custom icon, or null for the default. Only the path part of
     * the disk URL is used, so a page opened on another host than APP_URL still loads it.
     */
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

    /** MIME type for the <link type> attribute. */
    public function type(): ?string
    {
        $path = $this->path();

        return match ($path === null ? null : strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'svg' => 'image/svg+xml',
            'png' => 'image/png',
            'ico' => 'image/x-icon',
            default => null,
        };
    }

    public function store(UploadedFile $file, User $by): string
    {
        $extension = strtolower($file->getClientOriginalExtension());
        $name = 'favicon-'.Str::lower(Str::random(12)).'.'.$extension;
        $path = $file->storeAs(self::DIRECTORY, $name, 'public');

        if ($path === false) {
            throw new RuntimeException('The favicon could not be saved.');
        }

        $previous = $this->path();
        $this->settings->set(PlatformSettingKey::Favicon, $path, $by);
        $this->deleteFile($previous);

        return $path;
    }

    public function reset(User $by): void
    {
        $previous = $this->path();
        $this->settings->set(PlatformSettingKey::Favicon, '', $by); // the column is NOT NULL
        $this->deleteFile($previous);
    }

    /**
     * An SVG is a document that can run script when opened directly from /storage, so
     * anything beyond plain shapes is refused.
     */
    public static function svgIsSafe(string $contents): bool
    {
        if (preg_match('/<svg[\s>]/i', $contents) !== 1 || preg_match('/<\s*(html|body)\b/i', $contents) === 1) {
            return false;
        }

        return preg_match('/<\s*(script|foreignObject|iframe|embed|object|use)\b|\bon[a-z]+\s*=|javascript:|<!ENTITY|xlink:href\s*=\s*["\']\s*(?!#)|\bhref\s*=\s*["\']\s*(?!#)/i', $contents) !== 1;
    }

    private function deleteFile(?string $path): void
    {
        if ($path !== null && str_starts_with($path, self::DIRECTORY.'/')) {
            Storage::disk('public')->delete($path);
        }
    }
}
