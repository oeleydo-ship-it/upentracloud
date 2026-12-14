<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Domains\Platform\Actions\SuspendUser;
use App\Domains\SourceControl\Services\GitHubOAuth;
use App\Http\Responses\GenericPasswordResetLinkResponse;
use App\Http\Responses\SignInRedirect;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Don't reveal whether an email has an account on the forgot-password form.
        $this->app->bind(FailedPasswordResetLinkRequestResponse::class, GenericPasswordResetLinkResponse::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();

        // Lets the redirect that follows a sign-in fall back to the dashboard if the page it
        // returns to has gone (see SignInRedirect). Not for a silent remember-me sign-in.
        Event::listen(function (Login $event): void {
            $guard = Auth::guard($event->guard);

            if (! method_exists($guard, 'viaRemember') || ! $guard->viaRemember()) {
                SignInRedirect::markFresh();
            }
        });
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::createUsersUsing(CreateNewUser::class);

        // Fortify's own lookup, plus a clear refusal for suspended accounts. Only after the
        // password checks out, so the message doesn't reveal which emails are suspended.
        Fortify::authenticateUsing(function (Request $request): ?User {
            $email = $request->input(Fortify::username());
            $password = $request->input('password');

            if (! is_string($email) || ! is_string($password) || $password === '') {
                return null;
            }

            $user = User::query()->where(Fortify::username(), $email)->first();

            // Hash something for unknown emails too, so response time doesn't reveal accounts.
            $passwordMatches = Hash::check($password, $user === null ? $this->dummyHash() : $user->password);

            if ($user === null || ! $passwordMatches) {
                return null;
            }

            if ($user->isSuspended()) {
                throw ValidationException::withMessages([Fortify::username() => SuspendUser::SIGN_IN_MESSAGE]);
            }

            return $user;
        });
    }

    /** Hash of a random string, made once per app boot with the app's hashing cost. */
    private ?string $dummyHash = null;

    private function dummyHash(): string
    {
        return $this->dummyHash ??= Hash::make(Str::random(40));
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/login', [
            'canResetPassword' => Features::enabled(Features::resetPasswords()),
            'status' => $request->session()->get('status'),
            'githubSignIn' => app(GitHubOAuth::class)->signInEnabled(),
            'canRegister' => Features::enabled(Features::registration()),
        ]));

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/reset-password', [
            'email' => $request->email,
            'token' => $request->route('token'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/forgot-password', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::verifyEmailView(fn (Request $request) => Inertia::render('auth/verify-email', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::registerView(fn () => Inertia::render('auth/register', [
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            'githubSignIn' => app(GitHubOAuth::class)->signInEnabled(),
        ]));

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/two-factor-challenge'));

        Fortify::confirmPasswordView(fn () => Inertia::render('auth/confirm-password'));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id').'|'.$request->ip());
        });

        // Fortify has no limiter for these forms; ThrottleAuthForms applies them.
        RateLimiter::for('register', fn (Request $request) => [
            Limit::perMinute(5)->by('register|'.$request->ip()),
            Limit::perHour(20)->by('register-hourly|'.$request->ip()),
        ]);

        RateLimiter::for('password-reset-link', fn (Request $request) => [
            Limit::perMinute(5)->by('reset-link|'.$request->ip()),
            Limit::perHour(10)->by('reset-link-email|'.Str::lower((string) $request->input('email'))),
        ]);

        RateLimiter::for('password-reset', fn (Request $request) => Limit::perMinute(5)->by('reset|'.$request->ip()));

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        RateLimiter::for('passkeys', function (Request $request) {
            return Limit::perMinute(10)->by(
                ($request->input('credential.id') ?: $request->session()->getId()).'|'.$request->ip(),
            );
        });
    }
}
