<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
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
            'settings' => $settings->serverModes(),
        ]);
    }

    public function update(Request $request, PlatformSettings $settings): RedirectResponse
    {
        $validated = $request->validate([
            'managed' => ['required', 'boolean'],
            'own_provider' => ['required', 'boolean'],
            'byo' => ['required', 'boolean'],
        ]);

        /** @var User $user */
        $user = $request->user();

        $settings->set(PlatformSettingKey::ManagedServersEnabled, (bool) $validated['managed'], $user);
        $settings->set(PlatformSettingKey::OwnProviderServersEnabled, (bool) $validated['own_provider'], $user);
        $settings->set(PlatformSettingKey::ByoServersEnabled, (bool) $validated['byo'], $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Platform settings saved.']);

        return back();
    }
}
