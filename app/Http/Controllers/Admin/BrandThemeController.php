<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\BrandTheme;
use App\Domains\Platform\Services\PlatformSettings;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** The platform's default panel colours, for every user who hasn't picked their own. */
class BrandThemeController extends Controller
{
    public function update(Request $request, PlatformSettings $settings): RedirectResponse
    {
        $validated = $request->validate(BrandTheme::rules(), BrandTheme::messages());

        /** @var User $user */
        $user = $request->user();
        $settings->set(PlatformSettingKey::BrandTheme, BrandTheme::normalize($validated), $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Default colours saved.']);

        return back();
    }

    /** Back to Teal. */
    public function destroy(Request $request, PlatformSettings $settings): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $settings->set(PlatformSettingKey::BrandTheme, '', $user); // the column is NOT NULL; '' reads as Teal

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Default colours reset to Teal.']);

        return back();
    }
}
