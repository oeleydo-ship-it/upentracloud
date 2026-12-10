<?php

declare(strict_types=1);

use App\Domains\Monitoring\Enums\AlertSeverity;
use App\Domains\Monitoring\Enums\AlertStatus;
use App\Domains\Monitoring\Models\Alert;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\WordPressSecurity\Actions\StartScan;
use App\Domains\WordPressSecurity\Enums\FindingStatus;
use App\Domains\WordPressSecurity\Jobs\RunVulnerabilityScan;
use App\Domains\WordPressSecurity\Models\WpSecurityFinding;
use App\Domains\WordPressSecurity\Services\SecurityAlerts;
use Illuminate\Support\Facades\Queue;

beforeEach(fn () => $this->ssh = FakeSshService::install());

function scanOnce($app): void
{
    Queue::fake();
    $scan = app(StartScan::class)->handle($app, null);
    app()->call([new RunVulnerabilityScan($scan->id), 'handle']);
}

it('opens one critical alert per High finding and dedupes it on re-scan', function () {
    $advisory = advisory('plugin', 'contact-form-7', upTo('5.3.1'));
    fakeWordPress($this->ssh, ['contact-form-7' => '5.0']);
    $app = templateApp();

    scanOnce($app);
    scanOnce($app);

    $alert = Alert::withoutTeamScope()->sole();
    expect($alert->type)->toBe(Alert::TYPE_WORDPRESS_SECURITY)
        ->and($alert->severity)->toBe(AlertSeverity::Critical)
        ->and($alert->fingerprint)->toBe("wp-vuln:{$app->id}:{$advisory->uuid}:plugin:contact-form-7")
        ->and($alert->occurrences)->toBe(2)
        ->and($alert->title)->toContain($app->name);
});

it('raises a warning for Medium and nothing for Low', function () {
    advisory('plugin', 'medium-plugin', upTo('*'), ['cvss_rating' => 'Medium']);
    advisory('plugin', 'low-plugin', upTo('*'), ['cvss_rating' => 'Low']);
    fakeWordPress($this->ssh, ['medium-plugin' => '1.0', 'low-plugin' => '1.0']);

    scanOnce(templateApp());

    expect(Alert::withoutTeamScope()->sole()->severity)->toBe(AlertSeverity::Warning);
});

it('resolves the alert when the finding is resolved or ignored', function () {
    advisory('plugin', 'contact-form-7', upTo('5.3.1'));
    fakeWordPress($this->ssh, ['contact-form-7' => '5.0']);
    $app = templateApp();
    scanOnce($app);

    $finding = WpSecurityFinding::withoutTeamScope()->sole();
    $finding->forceFill(['status' => FindingStatus::Ignored, 'ignore_reason' => 'Not used.'])->save();
    app(SecurityAlerts::class)->sync($app);

    expect(Alert::withoutTeamScope()->sole()->status)->toBe(AlertStatus::Resolved);
});

it('warns after two failed scans in a row and clears on success', function () {
    advisory('plugin', 'contact-form-7', upTo('5.3.1'));
    $app = templateApp();
    $this->ssh->respondTo('/docker run/', new CommandResult(0, "##UPENTRA_NOT_RUNNING\n", false));

    scanOnce($app);
    expect(Alert::withoutTeamScope()->where('fingerprint', "wp-scan-failed:{$app->id}")->exists())->toBeFalse();

    cache()->flush();
    scanOnce($app);
    $failed = Alert::withoutTeamScope()->where('fingerprint', "wp-scan-failed:{$app->id}")->sole();
    expect($failed->severity)->toBe(AlertSeverity::Warning);

    cache()->flush();
    fakeWordPress($this->ssh, ['contact-form-7' => '9.0']);
    scanOnce($app);
    expect($failed->fresh()->status)->toBe(AlertStatus::Resolved);
});
