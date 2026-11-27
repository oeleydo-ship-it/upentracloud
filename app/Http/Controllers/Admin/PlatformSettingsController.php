<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Billing\Models\MarkupRule;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Providers\Models\ProviderSize;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PlatformSettingsController extends Controller
{
    public function edit(PlatformSettings $settings): Response
    {
        return Inertia::render('admin/settings', [
            'settings' => [
                ...$settings->serverModes(),
                'waf' => (bool) $settings->get(PlatformSettingKey::WafEnabled),
                'email_verification' => (bool) $settings->get(PlatformSettingKey::EmailVerificationEnabled),
            ],
            'managedReadiness' => [
                'providerAccounts' => ProviderAccount::query()->whereNull('team_id')->count(),
                'hasGlobalMarkup' => MarkupRule::query()->where('scope', 'global')->exists(),
                'catalogSizes' => ProviderSize::query()->where('available', true)->count(),
            ],
        ]);
    }

    public function update(Request $request, PlatformSettings $settings): RedirectResponse
    {
        $validated = $request->validate([
            'managed' => ['required', 'boolean'],
            'own_provider' => ['required', 'boolean'],
            'byo' => ['required', 'boolean'],
            'waf' => ['sometimes', 'boolean'],
            'email_verification' => ['sometimes', 'boolean'],
        ]);

        /** @var User $user */
        $user = $request->user();

        $settings->set(PlatformSettingKey::ManagedServersEnabled, (bool) $validated['managed'], $user);
        $settings->set(PlatformSettingKey::OwnProviderServersEnabled, (bool) $validated['own_provider'], $user);
        $settings->set(PlatformSettingKey::ByoServersEnabled, (bool) $validated['byo'], $user);

        if (array_key_exists('waf', $validated)) {
            $settings->set(PlatformSettingKey::WafEnabled, (bool) $validated['waf'], $user);
        }

        if (array_key_exists('email_verification', $validated)) {
            $settings->set(PlatformSettingKey::EmailVerificationEnabled, (bool) $validated['email_verification'], $user);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Platform settings saved.']);

        return back();
    }
}
