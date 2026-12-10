<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Actions;

use App\Domains\Applications\Models\Application;
use App\Domains\WordPressSecurity\Enums\ScanStatus;
use App\Domains\WordPressSecurity\Exceptions\ScanAlreadyRunning;
use App\Domains\WordPressSecurity\Jobs\RunVulnerabilityScan;
use App\Domains\WordPressSecurity\Models\WpSecurityScan;
use App\Domains\WordPressSecurity\Services\SecurityLock;
use App\Models\User;

final class StartScan
{
    public function __construct(private readonly SecurityLock $lock) {}

    /**
     * @param  'manual'|'verify'  $trigger
     *
     * @throws ScanAlreadyRunning
     */
    public function handle(Application $app, ?User $by, string $trigger = 'manual'): WpSecurityScan
    {
        $scan = $this->lock->claim($app, fn () => WpSecurityScan::withoutTeamScope()->create([
            'team_id' => $app->team_id,
            'application_id' => $app->id,
            'requested_by' => $by?->id,
            'type' => WpSecurityScan::TYPE_VULNERABILITY,
            'trigger' => $trigger,
            'status' => ScanStatus::Queued,
            'stage' => 'queued',
        ]));

        RunVulnerabilityScan::dispatch($scan->id);

        return $scan;
    }
}
