<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Domains\Audit\Services\AuditLogger;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireStepUp;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;

/**
 * "Confirm it's you" for root-level tools: the account password, or a current 2FA code for
 * people who never set a password they know (signed up with GitHub).
 */
class StepUpController extends Controller
{
    public function store(Request $request, TwoFactorAuthenticationProvider $twoFactor, AuditLogger $audit): Response
    {
        $data = $request->validate([
            'password' => ['required_without:code', 'nullable', 'string', 'max:255'],
            'code' => ['required_without:password', 'nullable', 'string', 'digits:6'],
        ]);

        /** @var User $user */
        $user = $request->user();

        if (filled($data['password'] ?? null)) {
            if (! Hash::check((string) $data['password'], $user->password)) {
                throw ValidationException::withMessages(['password' => "That password isn't right."]);
            }
            $method = 'password';
        } else {
            $valid = $user->two_factor_confirmed_at !== null
                && $user->two_factor_secret !== null
                && $twoFactor->verify(decrypt($user->two_factor_secret), (string) $data['code']);

            if (! $valid) {
                throw ValidationException::withMessages(['code' => "That code isn't right."]);
            }
            $method = 'two_factor';
        }

        $request->session()->put(RequireStepUp::SESSION_KEY, now()->getTimestamp());
        $audit->record('user.identity_confirmed', $user, ['method' => $method]);

        return response()->noContent();
    }
}
