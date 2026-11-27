<?php

namespace App\Providers;

use App\Domains\Platform\Health\Checks\DatabaseCheck;
use App\Domains\Platform\Health\Checks\FailedJobsCheck;
use App\Domains\Platform\Health\Checks\HorizonCheck;
use App\Domains\Platform\Health\Checks\RedisCheck;
use App\Domains\Platform\Health\Checks\ReverbCheck;
use App\Domains\Platform\Health\Checks\SchedulerCheck;
use App\Domains\Platform\Health\SystemHealth;
use App\Models\PersonalAccessToken;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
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
        ], SystemHealth::TAG);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        $this->configureDefaults();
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
