<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Domains\Platform\Services\BrandTheme;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Settings > Appearance: light/dark (a cookie, client side) and the user's own panel colours. */
class AppearanceController extends Controller
{
    public function edit(Request $request, BrandTheme $themes): Response
    {
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('settings/appearance', [
            'theme' => $themes->forUser($user),
            'platformTheme' => $themes->platform(),
            'presets' => BrandTheme::presetOptions(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate(BrandTheme::rules(), BrandTheme::messages());

        /** @var User $user */
        $user = $request->user();
        $user->forceFill(['brand_theme' => BrandTheme::normalize($validated)])->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Colours saved.']);

        return back();
    }

    /** Back to the platform default. */
    public function destroy(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->forceFill(['brand_theme' => null])->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Colours reset to the platform default.']);

        return back();
    }
}
