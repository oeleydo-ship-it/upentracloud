<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Presenters\ApplicationPresenter;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Domains\Models\Domain;
use App\Domains\Domains\Services\FakeDnsResolver;
use App\Domains\Monitoring\Jobs\CheckDomainUptime;
use App\Domains\Monitoring\Jobs\CheckUptime;
use App\Domains\Monitoring\Jobs\PruneUptimeChecks;
use App\Domains\Monitoring\Models\Alert;
use App\Domains\Monitoring\Models\UptimeCheck;
use App\Domains\Servers\Enums\ServerStatus;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

/** A deployed app with one verified domain. */
function monitoredDomain(string $hostname = 'shop.example.com', string $certificate = 'issued', string $path = '/up'): Domain
{
    $dns = app()->bound('uptime-test-dns') ? app('uptime-test-dns') : tap(FakeDnsResolver::install(), fn ($fake) => app()->instance('uptime-test-dns', $fake));
    $dns->set($hostname, ['93.184.216.34']);
    $app = Application::factory()->create(['health_check_path' => $path]);
    Deployment::factory()->create(['application_id' => $app->id, 'status' => DeploymentStatus::Completed]);

    return Domain::query()->create([
        'team_id' => $app->team_id, 'application_id' => $app->id, 'hostname' => $hostname, 'kind' => 'custom',
        'verified_at' => now(), 'certificate_status' => $certificate,
    ]);
}

function checkUptime(Domain $domain, int $times = 1): void
{
    for ($i = 0; $i < $times; $i++) {
        app()->call([new CheckDomainUptime($domain->id), 'handle']);
    }
}

function uptimeAlert(Domain $domain): ?Alert
{
    return Alert::withoutGlobalScopes()->where('fingerprint', "uptime:{$domain->id}")->latest('id')->first();
}

it('checks every verified domain of deployed, live apps every five minutes', function () {
    Bus::fake([CheckDomainUptime::class]);
    $checked = monitoredDomain('a.example.com');
    $unverified = monitoredDomain('b.example.com');
    $unverified->forceFill(['verified_at' => null])->save();
    $maintenance = monitoredDomain('c.example.com');
    $maintenance->application->forceFill(['maintenance_mode' => true])->save();
    $neverDeployed = monitoredDomain('d.example.com');
    Deployment::withoutGlobalScopes()->where('application_id', $neverDeployed->application_id)->update(['status' => DeploymentStatus::Failed]);
    $serverDown = monitoredDomain('e.example.com');
    $serverDown->application->server->forceFill(['status' => ServerStatus::Offline])->save();

    (new CheckUptime)->handle();

    Bus::assertDispatchedTimes(CheckDomainUptime::class, 1);
    Bus::assertDispatched(CheckDomainUptime::class, fn (CheckDomainUptime $job) => $job->domainId === $checked->id);

    $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->description, 'website uptime'));
    expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('*/5 * * * *');
});

it('records an up check with status code and response time on the health path over https', function () {
    Http::fake(['https://shop.example.com/up' => Http::response('ok', 200)]);
    $domain = monitoredDomain();

    checkUptime($domain);

    $check = UptimeCheck::query()->where('domain_id', $domain->id)->sole();
    expect($check->up)->toBeTrue()
        ->and($check->status_code)->toBe(200)
        ->and($check->response_ms)->toBeInt()
        ->and($domain->fresh()->uptime_status)->toBe('up');
});

it('uses http when the domain has no certificate', function () {
    Http::fake(['http://plain.example.com/' => Http::response('ok', 200)]);
    $domain = monitoredDomain('plain.example.com', 'none', '/');

    checkUptime($domain);

    Http::assertSent(fn ($request) => $request->url() === 'http://plain.example.com/');
});

it('counts answers as up and only 5xx, timeouts and errors as down', function (int|string $answer, bool $up) {
    Http::fake(['*' => $answer === 'timeout'
        ? fn () => throw new ConnectionException('cURL error 28: Operation timed out')
        : Http::response('', (int) $answer)]);
    $domain = monitoredDomain();

    checkUptime($domain);

    expect(UptimeCheck::query()->where('domain_id', $domain->id)->sole()->up)->toBe($up);
})->with([
    '200' => [200, true],
    'redirect' => [301, true],
    'login required' => [401, true],
    'forbidden' => [403, true],
    'not found' => [404, true],
    'server error' => [500, false],
    'bad gateway' => [502, false],
    'timeout' => ['timeout', false],
]);

it('alerts the team on the second failed check in a row, not the first', function () {
    Http::fake(['*' => Http::response('', 503)]);
    $domain = monitoredDomain();

    checkUptime($domain);
    expect(uptimeAlert($domain))->toBeNull()
        ->and($domain->fresh()->uptime_status)->not->toBe('down')
        ->and($domain->fresh()->uptime_failures)->toBe(1);

    checkUptime($domain);
    $alert = uptimeAlert($domain);

    expect($domain->fresh()->uptime_status)->toBe('down')
        ->and($alert)->not->toBeNull()
        ->and($alert->type)->toBe(Alert::TYPE_APP_DOWN)
        ->and($alert->title)->toBe('shop.example.com is down')
        ->and($alert->message)->toContain('503')
        ->and($alert->server_id)->toBe($domain->application->server_id);
});

it('says when the site did not answer at all', function () {
    Http::fake(['*' => fn () => throw new ConnectionException('cURL error 28: Operation timed out after 10001 milliseconds')]);
    $domain = monitoredDomain();

    checkUptime($domain, 2);

    expect(uptimeAlert($domain)?->message)->toContain('No answer within 10 seconds');
});

it('resolves the alert when the site answers again', function () {
    Http::fakeSequence('*')->push('', 500)->push('', 500)->push('ok', 200);
    $domain = monitoredDomain();

    checkUptime($domain, 3);

    expect($domain->fresh()->uptime_status)->toBe('up')
        ->and(uptimeAlert($domain)?->resolved_at)->not->toBeNull();
});

it('does not alert when one failure is followed by a success', function () {
    Http::fakeSequence('*')->push('', 500)->push('ok', 200)->push('', 500);
    $domain = monitoredDomain();

    checkUptime($domain, 3);

    expect(uptimeAlert($domain))->toBeNull();
});

it('never requests a domain that resolves to a private address', function () {
    Http::fake();
    $domain = monitoredDomain('internal.example.com');
    app('uptime-test-dns')->set('internal.example.com', ['10.0.0.5']);

    checkUptime($domain);

    Http::assertNothingSent();
    $check = UptimeCheck::query()->where('domain_id', $domain->id)->sole();
    expect($check->up)->toBeFalse()->and($check->error)->toBe('internal.example.com points to a private or reserved address.');
});

it('prunes checks older than 30 days', function () {
    $domain = monitoredDomain();
    $old = UptimeCheck::query()->create(['domain_id' => $domain->id, 'application_id' => $domain->application_id, 'checked_at' => now()->subDays(31), 'up' => true]);
    $recent = UptimeCheck::query()->create(['domain_id' => $domain->id, 'application_id' => $domain->application_id, 'checked_at' => now()->subDays(29), 'up' => true]);

    (new PruneUptimeChecks)->handle();

    expect(UptimeCheck::query()->pluck('id')->all())->toBe([$recent->id])
        ->and(UptimeCheck::query()->find($old->id))->toBeNull();
});

it('presents uptime for the app page and the apps list', function () {
    $domain = monitoredDomain();
    foreach ([[true, 120], [true, 180], [false, null], [true, 150]] as $i => [$up, $ms]) {
        UptimeCheck::query()->create([
            'domain_id' => $domain->id, 'application_id' => $domain->application_id,
            'checked_at' => now()->subMinutes(20 - $i * 5), 'up' => $up, 'status_code' => $up ? 200 : 503, 'response_ms' => $ms,
        ]);
    }
    $domain->forceFill(['uptime_status' => 'up', 'uptime_checked_at' => now()->subMinutes(5)])->save();
    $presenter = app(ApplicationPresenter::class);

    $uptime = $presenter->uptime($domain->application);

    expect($uptime['status'])->toBe('up')
        ->and($uptime['uptime30d'])->toBe(75.0)
        ->and($uptime['domains'])->toHaveCount(1)
        ->and($uptime['domains'][0])->toMatchArray(['hostname' => 'shop.example.com', 'status' => 'up', 'statusCode' => 200, 'responseMs' => 150, 'uptime30d' => 75.0])
        ->and($uptime['hours'])->toHaveCount(24)
        ->and($presenter->summary($domain->application)['uptime'])->toMatchArray(['status' => 'up', 'uptime30d' => 75.0, 'responseMs' => 150]);
});

it('shows the app as down when any of its addresses is down', function () {
    $domain = monitoredDomain();
    $domain->forceFill(['uptime_status' => 'down'])->save();
    Domain::query()->create([
        'team_id' => $domain->team_id, 'application_id' => $domain->application_id, 'hostname' => 'app-2.upentra.test', 'kind' => 'platform',
        'verified_at' => now(), 'certificate_status' => 'issued', 'uptime_status' => 'up',
    ]);

    expect(app(ApplicationPresenter::class)->uptime($domain->application->fresh())['status'])->toBe('down');
});

it('falls back to HEAD when GET times out so slow live sites are not marked down', function () {
    Http::fake(function ($request) {
        if ($request->method() === 'GET') {
            throw new ConnectionException('cURL error 28: Operation timed out');
        }

        return Http::response('', 200);
    });
    $domain = monitoredDomain('slow-cms.example.com');

    checkUptime($domain);

    $check = UptimeCheck::query()->where('domain_id', $domain->id)->sole();
    expect($check->up)->toBeTrue()
        ->and($check->status_code)->toBe(200)
        ->and($domain->fresh()->uptime_status)->toBe('up');
});

it('runs a real-time live uptime check via endpoint and resolves stale down alerts', function () {
    Http::fake(['https://live-check.example.com/up' => Http::response('ok', 200)]);
    $domain = monitoredDomain('live-check.example.com');
    $domain->forceFill(['uptime_status' => 'down', 'uptime_failures' => 3])->save();

    $user = $domain->application->team->owner;
    $user->forceFill(['current_team_id' => $domain->application->team_id])->save();

    $response = $this->actingAs($user)
        ->postJson("/apps/{$domain->application->ulid}/uptime/check");

    $response->assertOk()
        ->assertJsonPath('uptime.status', 'up')
        ->assertJsonPath('results.0.hostname', 'live-check.example.com')
        ->assertJsonPath('results.0.up', true)
        ->assertJsonPath('results.0.statusCode', 200)
        ->assertJsonPath('results.0.resolvedIp', '93.184.216.34');

    expect($domain->fresh()->uptime_status)->toBe('up')
        ->and($domain->fresh()->uptime_failures)->toBe(0);
});
