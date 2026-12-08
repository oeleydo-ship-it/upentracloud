<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Backups\Exceptions\StorageException;
use App\Domains\Billing\BillingServiceProvider;
use App\Domains\BuildBoost\Services\ArtifactStore;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Repositories\ProviderAccountRepository;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * The Build boost section of the platform settings: the switch, the provider machines run on
 * (hourly-billed providers only), per-minute prices, concurrency limits and the artifact bucket.
 * The bucket key and secret are stored encrypted; the secret is never sent back.
 */
class BuildBoostSettingsController extends Controller
{
    /** Providers that bill by the hour; Contabo bills by the month. */
    public const PROVIDERS = [ProviderType::DigitalOcean, ProviderType::Hetzner];

    public function update(Request $request, PlatformSettings $settings): RedirectResponse
    {
        $price = ['required', 'numeric', 'min:0', 'max:10'];
        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
            'provider' => ['required', Rule::in(array_map(fn (ProviderType $type) => $type->value, self::PROVIDERS))],
            'price_8gb' => $price,
            'price_16gb' => $price,
            'team_limit' => ['required', 'integer', 'min:1', 'max:100'],
            'platform_limit' => ['required', 'integer', 'min:1', 'max:1000'],
            'bucket_endpoint' => ['nullable', 'url:https', 'max:255'],
            'bucket_region' => ['nullable', 'string', 'max:64'],
            'bucket_name' => ['nullable', 'string', 'max:255'],
            'bucket_key' => ['nullable', 'string', 'max:255'],
            'bucket_secret' => ['nullable', 'string', 'max:255'],
            'clear_bucket_secret' => ['sometimes', 'boolean'],
        ], [
            'provider.in' => 'Build machines run on DigitalOcean or Hetzner, which bill by the hour.',
        ]);

        /** @var User $user */
        $user = $request->user();
        $text = fn (string $field): string => trim((string) ($validated[$field] ?? ''));

        $settings->set(PlatformSettingKey::BuildBoostEnabled, (bool) $validated['enabled'], $user);
        $settings->set(PlatformSettingKey::BuildBoostProvider, $validated['provider'], $user);
        $settings->set(PlatformSettingKey::BuildBoostPrice8gb, $text('price_8gb'), $user);
        $settings->set(PlatformSettingKey::BuildBoostPrice16gb, $text('price_16gb'), $user);
        $settings->set(PlatformSettingKey::BuildBoostTeamLimit, (int) $validated['team_limit'], $user);
        $settings->set(PlatformSettingKey::BuildBoostPlatformLimit, (int) $validated['platform_limit'], $user);
        // Empty strings, not null: the value column is NOT NULL.
        $settings->set(PlatformSettingKey::BuildBoostBucketEndpoint, rtrim($text('bucket_endpoint'), '/'), $user);
        $settings->set(PlatformSettingKey::BuildBoostBucketRegion, $text('bucket_region'), $user);
        $settings->set(PlatformSettingKey::BuildBoostBucketName, $text('bucket_name'), $user);
        $settings->set(PlatformSettingKey::BuildBoostBucketKey, $text('bucket_key') !== '' ? Crypt::encryptString($text('bucket_key')) : '', $user);

        if ((bool) ($validated['clear_bucket_secret'] ?? false)) {
            $settings->set(PlatformSettingKey::BuildBoostBucketSecret, '', $user);
        } elseif ($text('bucket_secret') !== '') {
            $settings->set(PlatformSettingKey::BuildBoostBucketSecret, Crypt::encryptString($text('bucket_secret')), $user);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Build boost settings saved.']);

        return back();
    }

    /** Writes and deletes a small object with the saved bucket settings. */
    public function test(ArtifactStore $artifacts): RedirectResponse
    {
        try {
            $artifacts->test();
        } catch (StorageException $e) {
            throw ValidationException::withMessages(['bucket' => "The bucket test failed: {$e->getMessage()}"]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'The Build boost bucket works: wrote and deleted a test file.']);

        return back();
    }

    /** @return array<string, mixed> */
    public static function props(PlatformSettings $settings): array
    {
        $text = fn (PlatformSettingKey $key): string => is_scalar($value = $settings->get($key)) ? (string) $value : '';
        $secret = BillingServiceProvider::decryptSetting($settings->get(PlatformSettingKey::BuildBoostBucketSecret));

        return [
            'enabled' => (bool) $settings->get(PlatformSettingKey::BuildBoostEnabled),
            'provider' => $text(PlatformSettingKey::BuildBoostProvider),
            'providers' => array_map(fn (ProviderType $type) => ['value' => $type->value, 'label' => $type->label()], self::PROVIDERS),
            'price_8gb' => $text(PlatformSettingKey::BuildBoostPrice8gb),
            'price_16gb' => $text(PlatformSettingKey::BuildBoostPrice16gb),
            'team_limit' => (int) $settings->get(PlatformSettingKey::BuildBoostTeamLimit),
            'platform_limit' => (int) $settings->get(PlatformSettingKey::BuildBoostPlatformLimit),
            'bucket_endpoint' => $text(PlatformSettingKey::BuildBoostBucketEndpoint),
            'bucket_region' => $text(PlatformSettingKey::BuildBoostBucketRegion),
            'bucket_name' => $text(PlatformSettingKey::BuildBoostBucketName),
            'bucket_key' => BillingServiceProvider::decryptSetting($settings->get(PlatformSettingKey::BuildBoostBucketKey)) ?? '',
            'has_bucket_secret' => is_string($secret) && trim($secret) !== '',
            'bucket_configured' => app(ArtifactStore::class)->configured(),
            'has_platform_account' => collect(self::PROVIDERS)->contains(fn (ProviderType $type) => app(ProviderAccountRepository::class)->platformFor($type) !== null),
        ];
    }
}
