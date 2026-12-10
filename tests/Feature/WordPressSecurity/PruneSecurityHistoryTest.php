<?php

declare(strict_types=1);

use App\Domains\WordPressSecurity\Enums\FindingStatus;
use App\Domains\WordPressSecurity\Enums\Severity;
use App\Domains\WordPressSecurity\Jobs\PruneSecurityHistory;
use App\Domains\WordPressSecurity\Models\WpSecurityAction;
use App\Domains\WordPressSecurity\Models\WpSecurityFinding;
use App\Domains\WordPressSecurity\Models\WpSecurityScan;
use App\Domains\WordPressSecurity\Models\WpSecurityState;
use Illuminate\Support\Str;

it('keeps six months of scans and changes and a year of resolved findings', function () {
    $app = templateApp();
    $scan = fn (int $days) => tap(WpSecurityScan::withoutTeamScope()->create(['team_id' => $app->team_id, 'application_id' => $app->id, 'type' => 'vulnerability', 'trigger' => 'manual', 'status' => 'completed']))
        ->forceFill(['created_at' => now()->subDays($days)])->save();
    $scan(200);
    $scan(10);
    $latestOld = WpSecurityScan::withoutTeamScope()->create(['team_id' => $app->team_id, 'application_id' => $app->id, 'type' => 'vulnerability', 'trigger' => 'manual', 'status' => 'completed']);
    $latestOld->forceFill(['created_at' => now()->subDays(300)])->save();
    WpSecurityState::for($app)->forceFill(['last_scan_id' => $latestOld->id])->save();

    $action = WpSecurityAction::withoutTeamScope()->create(['team_id' => $app->team_id, 'application_id' => $app->id, 'kind' => 'plugin_install', 'target' => 'wordfence', 'status' => 'succeeded']);
    $action->forceFill(['created_at' => now()->subDays(200)])->save();

    $finding = fn (FindingStatus $status, ?int $resolvedDaysAgo) => WpSecurityFinding::withoutTeamScope()->forceCreate([
        'ulid' => (string) Str::ulid(), 'team_id' => $app->team_id, 'application_id' => $app->id,
        'vulnerability_uuid' => advisory('plugin', 'p'.Str::random(6), upTo('9'))->uuid,
        'component_type' => 'plugin', 'component_slug' => 'x'.Str::random(6), 'installed_version' => '1.0',
        'severity' => Severity::High, 'status' => $status, 'first_detected_at' => now()->subYears(2), 'last_seen_at' => now()->subYears(2),
        'resolved_at' => $resolvedDaysAgo === null ? null : now()->subDays($resolvedDaysAgo),
    ]);
    $finding(FindingStatus::Resolved, 400);
    $finding(FindingStatus::Resolved, 30);
    $finding(FindingStatus::Open, null);

    (new PruneSecurityHistory)->handle();

    expect(WpSecurityScan::withoutTeamScope()->count())->toBe(2)
        ->and(WpSecurityScan::withoutTeamScope()->whereKey($latestOld->id)->exists())->toBeTrue()
        ->and(WpSecurityAction::withoutTeamScope()->count())->toBe(0)
        ->and(WpSecurityFinding::withoutTeamScope()->count())->toBe(2);
});
