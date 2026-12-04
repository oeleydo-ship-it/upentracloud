<?php

namespace App\Providers;

use App\Domains\Billing\Services\TeamPlan;
use App\Domains\Platform\Health\Checks\DatabaseCheck;
use App\Domains\Platform\Health\Checks\FailedJobsCheck;
use App\Domains\Platform\Health\Checks\HorizonCheck;
use App\Domains\Platform\Health\Checks\ProductionConfigCheck;
use App\Domains\Platform\Health\Checks\RedisCheck;
use App\Domains\Platform\Health\Checks\ReverbCheck;
use App\Domains\Platform\Health\Checks\SchedulerCheck;
use App\Domains\Platform\Health\SystemHealth;
use App\Domains\Teams\Models\Team;
use App\Models\PersonalAccessToken;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Order is the order on the admin health page.
        $this->app->tag([
            DatabaseCheck::class,
            RedisCheck::class,
            HorizonCheck::class,
            SchedulerCheck::class,
            ReverbCheck::class,
            FailedJobsCheck::class,
            ProductionConfigCheck::class,
        ], SystemHealth::TAG);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        $this->configureDefaults();
        $this->configureApiRateLimits();
    }

    /**
     * Budgets per personal access token, so one noisy integration can't use up
     * a teammate's. auth:sanctum runs first, so the IP key is only a fallback.
     */
    protected function configureApiRateLimits(): void
    {
        $key = function (Request $request): string {
            $token = $request->user()?->currentAccessToken();

            return $token instanceof PersonalAccessToken ? 'token:'.$token->getKey() : 'ip:'.$request->ip();
        };

        // The read budget follows the token team's plan; the write budget is the same for everyone.
        $perMinute = function (Request $request): int {
            $token = $request->user()?->currentAccessToken();
            $team = $token instanceof PersonalAccessToken && $token->team_id !== null ? Team::query()->find($token->team_id) : null;

            return $team === null ? 60 : max(1, TeamPlan::for($team)->api_requests_per_minute);
        };

        RateLimiter::for('api-v1', fn (Request $request) => Limit::perMinute($perMinute($request))->by('api-v1|'.$key($request)));
        RateLimiter::for('api-v1-writes', fn (Request $request) => Limit::perMinute(10)->by('api-v1-writes|'.$key($request)));
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
