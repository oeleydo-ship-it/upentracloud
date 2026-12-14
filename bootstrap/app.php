<?php

use App\Http\Middleware\ContentSecurityPolicy;
use App\Http\Middleware\EnforceTeamIpAllowlist;
use App\Http\Middleware\EnsureAccountActive;
use App\Http\Middleware\EnsureEmailIsVerifiedWhenEnabled;
use App\Http\Middleware\EnsureInstalled;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Http\Middleware\EnsureWebTerminalEnabled;
use App\Http\Middleware\ExpireIdleSuperAdminSessions;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RequireStepUp;
use App\Http\Middleware\RequireTeamTwoFactor;
use App\Http\Middleware\ResolveCurrentTeam;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\ThrottleAuthForms;
use App\Http\Middleware\WebApplicationFirewall;
use App\Http\Responses\SignInRedirect;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        then: function (): void {
            Route::middleware('installer')->group(base_path('routes/install.php'));

            Route::middleware(['web', 'auth', 'verified', 'super-admin'])
                ->prefix('admin')
                ->name('admin.')
                ->group(base_path('routes/admin.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->alias([
            'super-admin' => EnsureSuperAdmin::class,
            // Password or 2FA code in the last 15 minutes, for root-level tools and deletes.
            'step-up' => RequireStepUp::class,
            'web-terminal' => EnsureWebTerminalEnabled::class,
            'verified' => EnsureEmailIsVerifiedWhenEnabled::class,
            // API token abilities (read, write, deploy); the team role is still checked by policies.
            'ability' => CheckForAnyAbility::class,
            'abilities' => CheckAbilities::class,
        ]);

        // Called with curl from customers' servers; protected by the single-use token instead.
        $middleware->validateCsrfTokens(except: ['byo/*', 'webhooks/*', 'csp-report']);

        $middleware->api(append: [
            SecurityHeaders::class,
            WebApplicationFirewall::class,
            EnsureAccountActive::class,
            ResolveCurrentTeam::class,
            EnforceTeamIpAllowlist::class,
            RequireTeamTwoFactor::class,
        ]);

        // First-run wizard: before the session starts, so it works without Redis/DB.
        $middleware->web(prepend: [EnsureInstalled::class]);

        // The wizard itself skips the database-backed web middleware (WAF settings,
        // teams, IP allowlists), which can't run before the install exists.
        $middleware->group('installer', [
            EnsureInstalled::class,
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            ShareErrorsFromSession::class,
            ValidateCsrfToken::class,
            SubstituteBindings::class,
            SecurityHeaders::class,
            ContentSecurityPolicy::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
        ]);

        $middleware->web(append: [
            SecurityHeaders::class,
            ContentSecurityPolicy::class,
            WebApplicationFirewall::class,
            ThrottleAuthForms::class,
            // Ends other signed-in sessions (and remember-me cookies) once the password changes.
            AuthenticateSession::class,
            ExpireIdleSuperAdminSessions::class,
            EnsureAccountActive::class,
            ResolveCurrentTeam::class,
            EnforceTeamIpAllowlist::class,
            RequireTeamTwoFactor::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        // The tenant must be known before route-model binding runs, so team-scoped
        // bindings 404 for other teams' records.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: ResolveCurrentTeam::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Sign-in returns to the remembered page: never a background request's URL, and the
        // dashboard instead of a 404 if that page has gone meanwhile.
        $exceptions->render(SignInRedirect::unauthenticated(...));
        $exceptions->render(SignInRedirect::notFound(...));
    })->create();
