<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Models\AuditLog;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\WordPressSecurity\Enums\ActionStatus;
use App\Domains\WordPressSecurity\Enums\FindingStatus;
use App\Domains\WordPressSecurity\Enums\Severity;
use App\Domains\WordPressSecurity\Jobs\RunPluginAction;
use App\Domains\WordPressSecurity\Jobs\RunVulnerabilityScan;
use App\Domains\WordPressSecurity\Models\WpSecurityAction;
use App\Domains\WordPressSecurity\Models\WpSecurityFinding;
use App\Domains\WordPressSecurity\Models\WpSecurityScan;
use App\Domains\WordPressSecurity\Models\WpSecurityState;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    confirmedIdentity();
    $this->ssh = FakeSshService::install();
    Queue::fake();
});

function openFinding(Application $app, string $type = 'plugin', string $slug = 'contact-form-7'): WpSecurityFinding
{
    $advisory = advisory($type, $slug, upTo('9.9'), ['description' => 'Bad things.', 'cve' => 'CVE-2024-1', 'references' => ['https://example.test/advisory']]);

    return WpSecurityFinding::withoutTeamScope()->forceCreate([
        'ulid' => (string) Str::ulid(),
        'team_id' => $app->team_id,
        'application_id' => $app->id,
        'vulnerability_uuid' => $advisory->uuid,
        'component_type' => $type,
        'component_slug' => $slug,
        'component_name' => 'Contact Form 7',
        'installed_version' => '5.0',
        'fixed_version' => '5.3.2',
        'severity' => Severity::High,
        'status' => FindingStatus::Open,
        'first_detected_at' => now(),
        'last_seen_at' => now(),
    ]);
}

it('shows the overview as Not Scanned before any scan', function () {
    $app = templateApp();
    fakeWordPress($this->ssh);
    $owner = appOwner($app);

    $this->actingAs($owner)->postJson("/apps/{$app->ulid}/security/readiness")->assertOk()->assertJsonPath('readiness.state', 'ready');

    $this->actingAs($owner)->getJson("/apps/{$app->ulid}/security")
        ->assertOk()
        ->assertJsonPath('score.value', null)
        ->assertJsonPath('cards.lastScan', null)
        ->assertJsonPath('readiness.state', 'ready')
        ->assertJsonPath('cards.plugins.of', 6);
});

it('lets viewers look but not act', function () {
    $app = templateApp();
    fakeWordPress($this->ssh);
    $finding = openFinding($app);
    $viewer = teamMember($app, TeamRole::Viewer);

    $this->actingAs($viewer)->getJson("/apps/{$app->ulid}/security")->assertOk();
    $this->actingAs($viewer)->postJson("/apps/{$app->ulid}/security/scans")->assertForbidden();
    $this->actingAs($viewer)->postJson("/apps/{$app->ulid}/security/findings/{$finding->ulid}/ignore", ['reason' => 'Not used on this site.'])->assertForbidden();
    $this->actingAs($viewer)->postJson("/apps/{$app->ulid}/security/plugins/wordfence/install")->assertForbidden();
});

it('has no security routes for apps that are not WordPress', function () {
    $app = templateApp('ghost');
    $owner = appOwner($app);

    $this->actingAs($owner)->getJson("/apps/{$app->ulid}/security")->assertNotFound();
    $this->actingAs($owner)->postJson("/apps/{$app->ulid}/security/scans")->assertNotFound();
    $this->actingAs($owner)->getJson("/apps/{$app->ulid}/security/plugins")->assertNotFound();
    $this->actingAs($owner)->get("/apps/{$app->ulid}")->assertInertia(fn (AssertableInertia $page) => $page->where('app.wordpress', false));
});

it('marks WordPress apps on the app page', function () {
    $app = templateApp();

    $this->actingAs(appOwner($app))->get("/apps/{$app->ulid}")->assertInertia(fn (AssertableInertia $page) => $page->where('app.wordpress', true));
});

it('keeps other teams out', function () {
    $app = templateApp();
    $finding = openFinding($app);
    $scan = WpSecurityScan::withoutTeamScope()->create(['team_id' => $app->team_id, 'application_id' => $app->id, 'type' => 'vulnerability', 'trigger' => 'manual', 'status' => 'completed']);
    $other = templateApp();
    $stranger = appOwner($other);

    $this->actingAs($stranger)->getJson("/apps/{$app->ulid}/security")->assertNotFound();
    $this->actingAs($stranger)->getJson("/apps/{$other->ulid}/security/scans/{$scan->ulid}")->assertNotFound();
    $this->actingAs($stranger)->postJson("/apps/{$other->ulid}/security/findings/{$finding->ulid}/ignore", ['reason' => 'Trying to hide it.'])->assertNotFound();
    expect($finding->fresh()->status)->toBe(FindingStatus::Open);
});

it('starts one scan at a time', function () {
    $app = templateApp();
    $owner = appOwner($app);

    $this->actingAs($owner)->postJson("/apps/{$app->ulid}/security/scans")->assertCreated()->assertJsonPath('scan.status', 'queued');
    $this->actingAs($owner)->postJson("/apps/{$app->ulid}/security/scans")->assertStatus(409);

    Queue::assertPushed(RunVulnerabilityScan::class, 1);
});

it('refuses a scan while a plugin change is running', function () {
    $app = templateApp();
    WpSecurityAction::withoutTeamScope()->create(['team_id' => $app->team_id, 'application_id' => $app->id, 'kind' => 'plugin_install', 'target' => 'wordfence', 'status' => ActionStatus::Running]);

    $this->actingAs(appOwner($app))->postJson("/apps/{$app->ulid}/security/scans")->assertStatus(409);
    Queue::assertNothingPushed();
});

it('shows scan progress and history', function () {
    $app = templateApp();
    $owner = appOwner($app);
    $id = $this->actingAs($owner)->postJson("/apps/{$app->ulid}/security/scans")->json('scan.id');

    $this->actingAs($owner)->getJson("/apps/{$app->ulid}/security/scans/{$id}")->assertOk()->assertJsonPath('scan.status', 'queued');
    $this->actingAs($owner)->getJson("/apps/{$app->ulid}/security/scans")->assertOk()->assertJsonCount(1, 'data');
    $this->actingAs($owner)->postJson("/apps/{$app->ulid}/security/scans/{$id}/cancel")->assertOk()->assertJsonPath('scan.status', 'cancelled');
});

it('lists findings with every advisory detail', function () {
    $app = templateApp();
    openFinding($app);

    $this->actingAs(appOwner($app))->getJson("/apps/{$app->ulid}/security/findings")
        ->assertOk()
        ->assertJsonPath('data.0.title', 'contact-form-7 advisory')
        ->assertJsonPath('data.0.component', 'Contact Form 7')
        ->assertJsonPath('data.0.installedVersion', '5.0')
        ->assertJsonPath('data.0.affected', ['* - 9.9'])
        ->assertJsonPath('data.0.severity', 'high')
        ->assertJsonPath('data.0.cve', 'CVE-2024-1')
        ->assertJsonPath('data.0.fixedVersion', '5.3.2')
        ->assertJsonPath('data.0.remediation', 'Update.')
        ->assertJsonPath('data.0.references', ['https://example.test/advisory'])
        ->assertJsonStructure(['data' => [['description', 'detectedAt', 'advisoryUrl', 'status']], 'attribution']);
});

it('ignores a finding only with a reason, and can undo it', function () {
    $app = templateApp();
    $finding = openFinding($app);
    $owner = appOwner($app);
    $url = "/apps/{$app->ulid}/security/findings/{$finding->ulid}";

    $this->actingAs($owner)->postJson("{$url}/ignore", ['reason' => 'short'])->assertUnprocessable();
    $this->actingAs($owner)->postJson("{$url}/ignore", ['reason' => 'The form is disabled on this site.'])->assertOk();

    expect($finding->fresh()->status)->toBe(FindingStatus::Ignored)
        ->and($finding->fresh()->ignore_reason)->toBe('The form is disabled on this site.')
        ->and(AuditLog::query()->where('action', 'wordpress.finding_ignored')->exists())->toBeTrue();

    $this->actingAs($owner)->postJson("{$url}/unignore")->assertOk();
    expect($finding->fresh()->status)->toBe(FindingStatus::Open);
});

it('verifies a finding with a fresh scan', function () {
    $app = templateApp();
    $finding = openFinding($app);

    $this->actingAs(appOwner($app))->postJson("/apps/{$app->ulid}/security/findings/{$finding->ulid}/verify")->assertCreated();

    expect(WpSecurityScan::withoutTeamScope()->sole()->trigger)->toBe('verify');
});

it('updates a vulnerable plugin, but sends core updates to the Updates panel', function () {
    $app = templateApp();
    WpSecurityState::for($app)->forceFill(['plugins' => [['slug' => 'contact-form-7', 'name' => 'Contact Form 7', 'status' => 'active', 'version' => '5.0', 'update_version' => '5.9']]])->save();
    $plugin = openFinding($app);
    $core = openFinding($app, 'core', 'wordpress');
    $owner = appOwner($app);

    $this->actingAs($owner)->postJson("/apps/{$app->ulid}/security/findings/{$plugin->ulid}/update")->assertCreated();
    Queue::assertPushed(RunPluginAction::class);
    expect(WpSecurityAction::withoutTeamScope()->sole()->kind)->toBe('plugin_update');

    $this->actingAs($owner)->postJson("/apps/{$app->ulid}/security/findings/{$core->ulid}/update")
        ->assertUnprocessable()
        ->assertJsonPath('error', "Update WordPress core from the app's Updates panel.");
});

it('returns 409 with the overlap when activation conflicts', function () {
    $app = templateApp();
    WpSecurityState::for($app)->forceFill(['plugins' => [
        ['slug' => 'wordfence', 'name' => 'Wordfence', 'status' => 'active', 'version' => '8.0', 'update_version' => null],
        ['slug' => 'limit-login-attempts-reloaded', 'name' => 'LLAR', 'status' => 'inactive', 'version' => '2.0', 'update_version' => null],
    ]])->save();
    $owner = appOwner($app);

    $this->actingAs($owner)->postJson("/apps/{$app->ulid}/security/plugins/limit-login-attempts-reloaded/activate")
        ->assertStatus(409)
        ->assertJsonPath('conflicts', ['wordfence']);
    $this->actingAs($owner)->postJson("/apps/{$app->ulid}/security/plugins/limit-login-attempts-reloaded/activate", ['confirm_conflicts' => true])
        ->assertCreated();
});

it('lists the plugin catalog with installed state', function () {
    $app = templateApp();
    WpSecurityState::for($app)->forceFill(['plugins' => [['slug' => 'wordfence', 'name' => 'Wordfence', 'status' => 'active', 'version' => '8.0', 'update_version' => '8.1']]])->save();
    Http::fake(['api.wordpress.org/*' => Http::response(['version' => '8.1'])]);

    $this->actingAs(appOwner($app))->getJson("/apps/{$app->ulid}/security/plugins")
        ->assertOk()
        ->assertJsonCount(6, 'plugins')
        ->assertJsonPath('plugins.0.slug', 'wordfence')
        ->assertJsonPath('plugins.0.installedVersion', '8.0')
        ->assertJsonPath('plugins.0.status', 'active')
        ->assertJsonPath('plugins.1.status', 'not_installed');
});

it('never sends secrets to the browser', function () {
    $app = templateApp();
    fakeWordPress($this->ssh);
    $app->production()->variables()->create(['key' => 'DB_PASSWORD', 'value' => 'super-secret-db-pass']);
    app(PlatformSettings::class)->set(PlatformSettingKey::WordfenceApiKey, Crypt::encryptString('wf-secret-key'), User::factory()->superAdmin()->create());
    openFinding($app);

    foreach (['', '/findings', '/plugins', '/scans'] as $path) {
        $body = $this->actingAs(appOwner($app))->getJson("/apps/{$app->ulid}/security{$path}")->getContent();
        expect($body)->not->toContain('super-secret-db-pass')->not->toContain('wf-secret-key');
    }
});

it('rate-limits scans', function () {
    $app = templateApp();
    $owner = appOwner($app);

    foreach (range(1, 6) as $i) {
        $this->actingAs($owner)->postJson("/apps/{$app->ulid}/security/scans");
    }

    $this->actingAs($owner)->postJson("/apps/{$app->ulid}/security/scans")->assertStatus(429);
});

it('loads the overview without waiting for the server', function () {
    $app = templateApp();

    $this->actingAs(appOwner($app))->getJson("/apps/{$app->ulid}/security")
        ->assertOk()
        ->assertJsonPath('readiness.state', 'checking');

    expect($this->ssh->scripts)->toBeEmpty();
});

it('does not ignore a finding that is already resolved', function () {
    $app = templateApp();
    $finding = openFinding($app);
    $finding->forceFill(['status' => FindingStatus::Resolved, 'resolved_at' => now()])->save();

    $this->actingAs(appOwner($app))->postJson("/apps/{$app->ulid}/security/findings/{$finding->ulid}/ignore", ['reason' => 'Not used on this site.'])
        ->assertUnprocessable();
    expect($finding->fresh()->status)->toBe(FindingStatus::Resolved);
});
