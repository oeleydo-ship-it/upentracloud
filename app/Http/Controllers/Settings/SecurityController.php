<?php

namespace App\Http\Controllers\Settings;

use App\Actions\Auth\ListUserSessions;
use App\Actions\Auth\RevokeUserSessions;
use App\Domains\Audit\Services\SecurityEventRecorder;
use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Http\Middleware\RequireTeamTwoFactor;
use App\Http\Requests\Settings\PasswordUpdateRequest;
use App\Http\Requests\Settings\TwoFactorAuthenticationRequest;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;

class SecurityController extends Controller
{
    /**
     * Show the user's security settings page.
     */
    public function edit(
        TwoFactorAuthenticationRequest $request,
        ListUserSessions $sessions,
        CurrentTeam $currentTeam,
        #[CurrentUser] User $user,
    ): Response {
        $props = [
            'canManageTwoFactor' => Features::canManageTwoFactorAuthentication(),
            'canManagePasskeys' => Features::canManagePasskeys(),
            'passkeys' => Features::canManagePasskeys()
                ? $request->user()
                    ->passkeys()
                    ->select(['id', 'name', 'credential', 'created_at', 'last_used_at'])
                    ->latest()
                    ->get()
                    ->map(fn ($passkey) => [
                        'id' => $passkey->id,
                        'name' => $passkey->name,
                        'authenticator' => $passkey->authenticator,
                        'created_at_diff' => $passkey->created_at->diffForHumans(),
                        'last_used_at_diff' => $passkey->last_used_at?->diffForHumans(),
                    ])
                    ->values()
                    ->all()
                : [],
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            'sessions' => $sessions->handle($user, $request->session()->getId()),
            'secondFactorRequired' => $this->secondFactorRequired($user, $currentTeam),
        ];

        if (Features::canManageTwoFactorAuthentication()) {
            $request->ensureStateIsValid();

            $props['twoFactorEnabled'] = $request->user()->hasEnabledTwoFactorAuthentication();
            $props['requiresConfirmation'] = Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm');
        }

        return Inertia::render('settings/security', $props);
    }

    /** Why this user must add 2FA or a passkey (admin area, or the current team), or null. */
    private function secondFactorRequired(User $user, CurrentTeam $currentTeam): ?string
    {
        if ($user->hasSecondFactor()) {
            return null;
        }

        if ($user->is_super_admin) {
            return EnsureSuperAdmin::SECOND_FACTOR_MESSAGE;
        }

        return $currentTeam->get()?->require_two_factor ? RequireTeamTwoFactor::MESSAGE : null;
    }

    /**
     * Update the user's password.
     */
    public function update(
        PasswordUpdateRequest $request,
        RevokeUserSessions $revoke,
        SecurityEventRecorder $recorder,
        #[CurrentUser] User $user,
    ): RedirectResponse {
        $user->update([
            'password' => $request->password,
        ]);

        // Whoever knew the old password must not stay signed in elsewhere.
        $revoked = $revoke->handle($user, $request->session()->getId());
        $request->session()->regenerate();
        $recorder->record('password.changed', $user, ['sessions_revoked' => $revoked]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Password updated. Other sessions were signed out.')]);

        return back();
    }

    /**
     * Sign the user out of every other browser and device.
     */
    public function destroyOtherSessions(
        Request $request,
        RevokeUserSessions $revoke,
        SecurityEventRecorder $recorder,
        #[CurrentUser] User $user,
    ): RedirectResponse {
        $request->validate(['password' => ['required', 'string', 'current_password']]);

        $revoked = $revoke->handle($user, $request->session()->getId());
        $recorder->record('sessions.revoked', $user, ['sessions_revoked' => $revoked]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Signed out of other sessions.')]);

        return back();
    }
}
