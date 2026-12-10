<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Services;

use App\Domains\Applications\Models\Application;
use App\Domains\WordPressSecurity\Enums\ActionStatus;
use App\Domains\WordPressSecurity\Enums\ScanStatus;
use App\Domains\WordPressSecurity\Exceptions\ScanAlreadyRunning;
use App\Domains\WordPressSecurity\Models\WpSecurityAction;
use App\Domains\WordPressSecurity\Models\WpSecurityScan;
use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * One scan or plugin change per app at a time. A short cache lock covers the
 * check-then-create, and queued or running rows are what count as busy.
 */
final class SecurityLock
{
    /**
     * @template T
     *
     * @param  Closure(): T  $create
     * @return T
     *
     * @throws ScanAlreadyRunning
     */
    public function claim(Application $app, Closure $create): mixed
    {
        $lock = Cache::lock("wp-security:{$app->id}", 10);

        if (! $lock->get()) {
            throw new ScanAlreadyRunning;
        }

        try {
            if ($this->busy($app)) {
                throw new ScanAlreadyRunning;
            }

            return $create();
        } finally {
            $lock->release();
        }
    }

    public function busy(Application $app): bool
    {
        return WpSecurityScan::withoutTeamScope()->where('application_id', $app->id)->whereIn('status', ScanStatus::activeValues())->exists()
            || WpSecurityAction::withoutTeamScope()->where('application_id', $app->id)
                ->whereIn('status', [ActionStatus::Queued->value, ActionStatus::Running->value])->exists();
    }
}
