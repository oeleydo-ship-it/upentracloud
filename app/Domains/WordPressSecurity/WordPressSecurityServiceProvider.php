<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity;

use App\Domains\Shared\DomainServiceProvider;
use Illuminate\Support\Facades\Route;

/** WordPress Security: vulnerability scans, security plugins and alerts for WordPress apps. */
final class WordPressSecurityServiceProvider extends DomainServiceProvider
{
    public function boot(): void
    {
        parent::boot();

        if (! $this->app->routesAreCached()) {
            Route::middleware(['web', 'auth', 'verified'])->group(base_path('routes/wordpress-security.php'));
        }
    }
}
