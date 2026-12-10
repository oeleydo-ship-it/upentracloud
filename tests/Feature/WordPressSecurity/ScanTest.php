<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\WordPressSecurity\Actions\StartScan;
use App\Domains\WordPressSecurity\Enums\FindingStatus;
use App\Domains\WordPressSecurity\Enums\ScanStatus;
use App\Domains\WordPressSecurity\Enums\Severity;
use App\Domains\WordPressSecurity\Exceptions\ScanAlreadyRunning;
use App\Domains\WordPressSecurity\Jobs\RunVulnerabilityScan;
use App\Domains\WordPressSecurity\Models\WpSecurityFinding;
use App\Domains\WordPressSecurity\Models\WpSecurityScan;
use App\Domains\WordPressSecurity\Models\WpSecurityState;
use Illuminate\Support\Facades\Queue;

beforeEach(fn () => $this->ssh = FakeSshService::install());

function runScan(Application $app, string $trigger = 'manual'): WpSecurityScan
{
    Queue::fake();
    $scan = app(StartScan::class)->handle($app, null, $trigger);
    app()->call([new RunVulnerabilityScan($scan->id), 'handle']);

    return $scan->fresh();
}

it('saves the inventory and opens a finding for a vulnerable plugin', function () {
    $advisory = advisory('plugin', 'contact-form-7', upTo('5.3.1'), patched: ['5.3.2']);
    fakeWordPress($this->ssh, ['contact-form-7' => '5.0', 'akismet' => '5.3']);
    $app = templateApp();

    $scan = runScan($app);

    expect($scan->status)->toBe(ScanStatus::Completed)
        ->and($scan->progress)->toBe(100)
        ->and($scan->summary['open'])->toBe(1)
        ->and($scan->started_at)->not->toBeNull()
        ->and($scan->finished_at)->not->toBeNull();

    $state = WpSecurityState::for($app);
    expect($state->wp_version)->toBe('6.7.1')
        ->and(collect($state->plugins)->pluck('slug')->all())->toBe(['contact-form-7', 'akismet'])
        ->and($state->score)->not->toBeNull()
        ->and($state->last_scan_id)->toBe($scan->id);

    $finding = WpSecurityFinding::withoutTeamScope()->sole();
    expect($finding->vulnerability_uuid)->toBe($advisory->uuid)
        ->and($finding->status)->toBe(FindingStatus::Open)
        ->and($finding->severity)->toBe(Severity::High)
        ->and($finding->installed_version)->toBe('5.0')
        ->and($finding->fixed_version)->toBe('5.3.2')
        ->and($finding->first_scan_id)->toBe($scan->id);
});

it('resolves a finding once a re-scan no longer matches it', function () {
    advisory('plugin', 'contact-form-7', upTo('5.3.1'));
    $app = templateApp();
    fakeWordPress($this->ssh, ['contact-form-7' => '5.0']);
    runScan($app);

    fakeWordPress($this->ssh, ['contact-form-7' => '5.9']);
    runScan($app, 'verify');

    $finding = WpSecurityFinding::withoutTeamScope()->sole();
    expect($finding->status)->toBe(FindingStatus::Resolved)
        ->and($finding->resolved_at)->not->toBeNull();
});

it('keeps an ignored finding ignored while it still matches', function () {
    advisory('plugin', 'contact-form-7', upTo('5.3.1'));
    $app = templateApp();
    fakeWordPress($this->ssh, ['contact-form-7' => '5.0']);
    runScan($app);
    WpSecurityFinding::withoutTeamScope()->update(['status' => FindingStatus::Ignored, 'ignore_reason' => 'Form is disabled on this site.', 'last_seen_at' => now()->subDay()]);

    runScan($app);

    $finding = WpSecurityFinding::withoutTeamScope()->sole();
    expect($finding->status)->toBe(FindingStatus::Ignored)
        ->and($finding->last_seen_at->isToday())->toBeTrue();
});

it('fails without inventing anything when no vulnerability data is set up', function () {
    fakeWordPress($this->ssh, ['contact-form-7' => '5.0']);
    $app = templateApp();

    $scan = runScan($app);

    expect($scan->status)->toBe(ScanStatus::Failed)
        ->and($scan->error)->toBe("The vulnerability database isn't set up yet. A super admin adds a Wordfence API key in Admin → Settings.")
        ->and(WpSecurityState::for($app)->wp_version)->toBe('6.7.1')
        ->and(WpSecurityState::for($app)->score)->toBeNull()
        ->and(WpSecurityFinding::withoutTeamScope()->count())->toBe(0);
});

it('fails with the readiness message when WordPress is not ready', function () {
    advisory('plugin', 'contact-form-7', upTo('5.3.1'));
    $this->ssh->respondTo('/docker run/', new CommandResult(0, "##UPENTRA_NOT_RUNNING\n", false));

    $scan = runScan(templateApp());

    expect($scan->status)->toBe(ScanStatus::Failed)
        ->and($scan->error)->toContain("isn't running")
        ->and(collect($this->ssh->scripts)->filter(fn ($s) => str_contains($s['script'], 'check-update')))->toHaveCount(0);
});

it('reads WP-CLI JSON even after PHP warnings', function () {
    advisory('plugin', 'contact-form-7', upTo('5.3.1'));
    fakeWordPress($this->ssh, ['contact-form-7' => '5.0'], noise: "PHP Warning:  Undefined array key \"x\" in /var/www/html/wp-content/plugins/old/old.php on line 3\nPHP Deprecated:  something\n");

    $scan = runScan(templateApp());

    expect($scan->status)->toBe(ScanStatus::Completed)
        ->and(WpSecurityFinding::withoutTeamScope()->count())->toBe(1);
});

it('stops at the next stage when cancelled', function () {
    advisory('plugin', 'contact-form-7', upTo('5.3.1'));
    fakeWordPress($this->ssh, ['contact-form-7' => '5.0']);
    $app = templateApp();
    Queue::fake();
    $scan = app(StartScan::class)->handle($app, null);
    $scan->forceFill(['cancel_requested' => true])->save();

    app()->call([new RunVulnerabilityScan($scan->id), 'handle']);

    expect($scan->fresh()->status)->toBe(ScanStatus::Cancelled)
        ->and(WpSecurityFinding::withoutTeamScope()->count())->toBe(0);
});

it('refuses a second scan while one is queued', function () {
    Queue::fake();
    $app = templateApp();
    app(StartScan::class)->handle($app, null);

    app(StartScan::class)->handle($app, null);
})->throws(ScanAlreadyRunning::class);

it('queues the scan job on the long queue', function () {
    Queue::fake();

    $scan = app(StartScan::class)->handle(templateApp(), null);

    expect($scan->status)->toBe(ScanStatus::Queued);
    Queue::assertPushed(RunVulnerabilityScan::class, fn (RunVulnerabilityScan $job) => $job->scanId === $scan->id && $job->queue === 'ssh');
});

it('fails rather than resolving theme findings when the themes cannot be listed', function () {
    advisory('theme', 'astra', upTo('4.0'));
    $app = templateApp();
    fakeWordPress($this->ssh, themes: ['astra' => '3.0']);
    runScan($app);

    fakeWordPress($this->ssh, themeListFails: true);
    $scan = runScan($app);

    expect($scan->status)->toBe(ScanStatus::Failed)
        ->and($scan->error)->toContain('themes')
        ->and(WpSecurityFinding::withoutTeamScope()->sole()->status)->toBe(FindingStatus::Open);
});

it('keeps a finding open when its version can no longer be read', function () {
    advisory('plugin', 'contact-form-7', upTo('5.3.1'));
    $app = templateApp();
    fakeWordPress($this->ssh, ['contact-form-7' => '5.0']);
    runScan($app);

    fakeWordPress($this->ssh, ['contact-form-7' => 'trunk']);
    runScan($app);

    expect(WpSecurityFinding::withoutTeamScope()->sole()->status)->toBe(FindingStatus::Open);
});

it('does not call core up to date when the update check failed', function () {
    advisory('plugin', 'nothing-here', upTo('1.0'));
    $app = templateApp();
    fakeWordPress($this->ssh, updateCheckFails: true);
    runScan($app);

    $core = collect(WpSecurityState::for($app)->score_breakdown['checks'])->firstWhere('key', 'core');
    expect($core['ran'])->toBeFalse()
        ->and($core['detail'])->not->toContain('up to date');
});

it('does not let a stuck scan lock the app forever', function () {
    $app = templateApp();
    $stuck = WpSecurityScan::withoutTeamScope()->create(['team_id' => $app->team_id, 'application_id' => $app->id, 'type' => 'vulnerability', 'trigger' => 'manual', 'status' => ScanStatus::Running]);
    $stuck->forceFill(['created_at' => now()->subMinutes(30), 'updated_at' => now()->subMinutes(30)])->save();
    Queue::fake();

    app(StartScan::class)->handle($app, null);

    expect($stuck->fresh()->status)->toBe(ScanStatus::Failed);
});

it('does not run a scan that was cancelled before the worker claimed it', function () {
    Queue::fake();
    $app = templateApp();
    fakeWordPress($this->ssh);
    $scan = app(StartScan::class)->handle($app, null);
    $job = new RunVulnerabilityScan($scan->id);
    $scan->forceFill(['status' => ScanStatus::Cancelled])->save();

    app()->call([$job, 'handle']);

    expect($scan->fresh()->status)->toBe(ScanStatus::Cancelled)
        ->and($this->ssh->scripts)->toBeEmpty();
});
