<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\WordPressSecurity\Intel\WordfenceFeed;
use App\Domains\WordPressSecurity\Jobs\SyncWordfenceFeed;
use App\Domains\WordPressSecurity\Models\WpVulnerability;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Inertia\Inertia;

/**
 * The Wordfence Intelligence key WordPress Security uses for vulnerability data. The key is
 * stored encrypted and never sent back to the browser; the page only learns whether one is saved.
 */
class WordfenceSettingsController extends Controller
{
    public function update(Request $request, PlatformSettings $settings): RedirectResponse
    {
        $validated = $request->validate([
            'api_key' => ['nullable', 'string', 'max:255'],
            'clear' => ['sometimes', 'boolean'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $key = trim((string) ($validated['api_key'] ?? ''));

        if ((bool) ($validated['clear'] ?? false)) {
            $settings->set(PlatformSettingKey::WordfenceApiKey, '', $user);
        } elseif ($key !== '') {
            $settings->set(PlatformSettingKey::WordfenceApiKey, Crypt::encryptString($key), $user);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Wordfence settings saved.']);

        return back();
    }

    public function sync(): RedirectResponse
    {
        SyncWordfenceFeed::dispatch();

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Downloading the Wordfence vulnerability feed. This takes a minute or two.']);

        return back();
    }

    /** @return array{hasKey: bool, syncedAt: string|null, count: int|null, error: string|null, advisories: int} */
    public static function props(PlatformSettings $settings): array
    {
        $count = $settings->get(PlatformSettingKey::WordfenceSyncCount);
        $syncedAt = $settings->get(PlatformSettingKey::WordfenceSyncedAt);
        $error = $settings->get(PlatformSettingKey::WordfenceSyncError);

        return [
            'hasKey' => app(WordfenceFeed::class)->hasKey(),
            'syncedAt' => is_string($syncedAt) ? $syncedAt : null,
            'count' => is_numeric($count) ? (int) $count : null,
            'error' => is_string($error) && $error !== '' ? $error : null,
            'advisories' => WpVulnerability::query()->count(),
        ];
    }
}
