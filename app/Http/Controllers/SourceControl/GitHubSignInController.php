<?php

declare(strict_types=1);

namespace App\Http\Controllers\SourceControl;

use App\Domains\Audit\Services\SecurityEventRecorder;
use App\Domains\Platform\Actions\SuspendUser;
use App\Domains\SourceControl\Services\GitHubOAuth;
use App\Domains\Teams\Actions\CreatePersonalTeam;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Socialite\Two\User as GitHubUser;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirect;
use Throwable;

/**
 * "Continue with GitHub" on the login and register pages. Asks only for the profile and
 * the verified email (read:user, user:email), so it is not a repository connection: that
 * still needs "Connect GitHub", which asks for repo and admin:repo_hook.
 *
 * A GitHub account already linked to a user signs in as that user. Otherwise the primary,
 * verified GitHub email links an existing user, or (when registration is open) creates one
 * with a personal team, the same as the register form. Two-factor users get the challenge.
 */
class GitHubSignInController extends Controller
{
    public function __construct(
        private readonly GitHubOAuth $oauth,
        private readonly CreatePersonalTeam $createPersonalTeam,
        private readonly SecurityEventRecorder $security,
    ) {}

    public function redirect(Request $request): SymfonyRedirect|RedirectResponse
    {
        if (! $this->oauth->signInEnabled()) {
            return $this->fail('Signing in with GitHub is not available.');
        }

        $request->session()->put(GitHubOAuthController::INTENT, 'login');

        return $this->oauth->driver()->setScopes(GitHubOAuth::SIGN_IN_SCOPES)->redirect();
    }

    /** Called by GitHubOAuthController::callback() for a guest who started this flow. */
    public function callback(Request $request): RedirectResponse
    {
        if (! $this->oauth->signInEnabled()) {
            return $this->fail('Signing in with GitHub is not available.');
        }

        try {
            /** @var GitHubUser $gitHub */
            $gitHub = $this->oauth->driver()->user();
        } catch (Throwable $e) {
            report($e);

            return $this->fail("GitHub didn't confirm the sign-in. Try again.");
        }

        $gitHubId = (string) $gitHub->getId();
        $user = User::query()->where('github_id', $gitHubId)->first();

        if ($user === null) {
            // Socialite fills this only with the primary email GitHub has verified.
            $email = $gitHub->getEmail();

            if (! is_string($email) || $email === '') {
                return $this->fail('Your GitHub account has no verified primary email. Verify one on GitHub, or sign up with email.');
            }

            $user = User::query()->where('email', $email)->first();

            if ($user !== null) {
                if ($user->github_id !== null) {
                    return $this->fail('That email already belongs to an account linked to a different GitHub user.');
                }

                $user->forceFill(['github_id' => $gitHubId])->save();
                $this->security->record('github.sign_in_linked', $user, ['username' => $gitHub->getNickname()]);
            } elseif (Features::enabled(Features::registration())) {
                $user = $this->register($gitHub, $email);
            } else {
                return $this->fail('No account uses that email, and sign-ups are closed.');
            }
        }

        // GitHub verified this address, so it counts as verified here.
        if ($user->email_verified_at === null && strcasecmp((string) $gitHub->getEmail(), $user->email) === 0) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        if ($user->isSuspended()) {
            return $this->fail(SuspendUser::SIGN_IN_MESSAGE);
        }

        if ($this->needsTwoFactor($user)) {
            $request->session()->put(['login.id' => $user->getKey(), 'login.remember' => false]);
            TwoFactorAuthenticationChallenged::dispatch($user);

            return redirect()->route('two-factor.login');
        }

        Auth::login($user);
        $request->session()->regenerate();
        $this->security->record('auth.github_sign_in', $user, ['username' => $gitHub->getNickname()]);

        return redirect()->intended(Fortify::redirects('login', '/dashboard'));
    }

    private function register(GitHubUser $gitHub, string $email): User
    {
        $user = DB::transaction(function () use ($gitHub, $email): User {
            $name = trim((string) ($gitHub->getName() ?: $gitHub->getNickname()));

            $user = User::create([
                'name' => $name !== '' ? Str::limit($name, 255, '') : $email,
                'email' => $email,
                // No password is shown to anyone; "Forgot your password?" sets one.
                'password' => Str::password(40),
            ]);
            $user->forceFill(['github_id' => (string) $gitHub->getId(), 'email_verified_at' => now()])->save();

            $this->createPersonalTeam->handle($user);

            return $user;
        });

        event(new Registered($user));

        return $user;
    }

    /** Same test as Fortify's RedirectIfTwoFactorAuthenticatable. */
    private function needsTwoFactor(User $user): bool
    {
        if (! Features::enabled(Features::twoFactorAuthentication())
            || ! in_array(TwoFactorAuthenticatable::class, class_uses_recursive($user), true)
            || $user->two_factor_secret === null) {
            return false;
        }

        return ! Fortify::confirmsTwoFactorAuthentication() || $user->two_factor_confirmed_at !== null;
    }

    private function fail(string $message): RedirectResponse
    {
        return redirect()->route('login')->withErrors(['email' => $message]);
    }
}
