<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Domains\Models\Domain;
use App\Domains\WordPressSecurity\Enums\FindingStatus;
use App\Domains\WordPressSecurity\Enums\Severity;
use App\Domains\WordPressSecurity\Models\WpSecurityFinding;
use App\Domains\WordPressSecurity\Models\WpSecurityState;
use App\Domains\WordPressSecurity\Services\SecurityScore;
use Illuminate\Support\Str;

function securedDomain(Application $app, ?DateTimeInterface $expires = null, string $certificate = 'issued'): void
{
    Domain::withoutTeamScope()->forceCreate([
        'ulid' => (string) Str::ulid(),
        'team_id' => $app->team_id,
        'application_id' => $app->id,
        'hostname' => Str::random(8).'.example.test',
        'kind' => 'custom',
        'is_primary' => true,
        'verified_at' => now(),
        'certificate_status' => $certificate,
        'certificate_expires_at' => $expires ?? now()->addDays(60),
    ]);
}

function finding(Application $app, Severity $severity, FindingStatus $status = FindingStatus::Open): void
{
    WpSecurityFinding::withoutTeamScope()->forceCreate([
        'ulid' => (string) Str::ulid(),
        'team_id' => $app->team_id,
        'application_id' => $app->id,
        'vulnerability_uuid' => (string) Str::uuid(),
        'component_type' => 'plugin',
        'component_slug' => Str::lower(Str::random(6)),
        'severity' => $severity,
        'status' => $status,
        'first_detected_at' => now(),
        'last_seen_at' => now(),
    ]);
}

function scannedState(Application $app, array $plugins = [], ?array $coreUpdate = null): WpSecurityState
{
    $state = WpSecurityState::for($app);
    $state->forceFill([
        'wp_version' => '6.7.1',
        'core_update' => $coreUpdate,
        'plugins' => array_map(fn ($slug, $p) => ['slug' => $slug, 'name' => $slug, 'status' => $p['status'] ?? 'active', 'version' => '1.0', 'update_version' => $p['update'] ?? null], array_keys($plugins), $plugins),
        'themes' => [],
        'inventory_at' => now(),
    ])->save();

    return $state;
}

it('takes points off only for checks that ran', function () {
    $app = templateApp();
    scannedState($app, coreUpdate: ['version' => '6.7.2']);
    securedDomain($app);
    finding($app, Severity::Critical);
    finding($app, Severity::Medium);
    finding($app, Severity::High, FindingStatus::Ignored);

    $score = app(SecurityScore::class)->compute($app);

    expect($score['score'])->toBe(59)
        ->and($score['rating'])->toBe('Needs Attention');
});

it('lists the checks that have not run yet', function () {
    $app = templateApp();
    scannedState($app);

    $checks = collect(app(SecurityScore::class)->compute($app)['checks'])->keyBy('key');

    foreach (['malware', 'integrity', 'hardening', 'permissions'] as $key) {
        expect($checks[$key]['ran'])->toBeFalse();
    }
    expect($checks['vulnerabilities']['ran'])->toBeTrue();
});

it('caps the vulnerability deduction', function () {
    $app = templateApp();
    scannedState($app, ['wordfence' => []]);
    securedDomain($app);
    foreach (range(1, 5) as $i) {
        finding($app, Severity::Critical);
    }

    expect(app(SecurityScore::class)->compute($app)['score'])->toBe(30);
});

it('counts plugin updates, missing SSL and expiring certificates', function () {
    $app = templateApp();
    scannedState($app, ['wordfence' => [], 'a' => ['update' => '2.0'], 'b' => ['update' => '2.0']]);

    expect(app(SecurityScore::class)->compute($app)['score'])->toBe(100 - 4 - 15);

    securedDomain($app, now()->addDays(5));
    expect(app(SecurityScore::class)->compute($app)['score'])->toBe(100 - 4 - 5);
});

it('gives login protection credit only when a login plugin is active', function () {
    $app = templateApp();
    securedDomain($app);

    scannedState($app, ['limit-login-attempts-reloaded' => ['status' => 'inactive']]);
    expect(app(SecurityScore::class)->compute($app)['score'])->toBe(95);

    scannedState($app, ['limit-login-attempts-reloaded' => []]);
    expect(app(SecurityScore::class)->compute($app)['score'])->toBe(100);
});

it('rates scores on the spec bands', function (int $score, string $rating) {
    expect(SecurityScore::rating($score))->toBe($rating);
})->with([
    [100, 'Excellent'], [90, 'Excellent'], [89, 'Good'], [75, 'Good'], [74, 'Needs Attention'],
    [50, 'Needs Attention'], [49, 'High Risk'], [25, 'High Risk'], [24, 'Critical'], [0, 'Critical'],
]);
