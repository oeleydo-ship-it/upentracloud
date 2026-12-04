<?php

declare(strict_types=1);

use App\Domains\Platform\Health\Checks\ProductionConfigCheck;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

/** A production setup with every setting right; each test breaks one. */
beforeEach(fn () => config([
    'app.env' => 'production',
    'app.debug' => false,
    'app.url' => 'https://panel.example.com',
    'session.secure' => true,
    'session.encrypt' => true,
    'trustedproxy.proxies' => '127.0.0.1',
]));

function productionCheck(): array
{
    $result = (new ProductionConfigCheck)->run();

    return [$result->status, $result->summary];
}

it('is down when debug is on in production', function () {
    config(['app.debug' => true]);

    [$status, $summary] = productionCheck();

    expect($status)->toBe('down')->and($summary)->toContain('APP_DEBUG is on');
});

it('warns about each unsafe setting', function (array $config, string $key) {
    config($config);

    [$status, $summary] = productionCheck();

    expect($status)->toBe('warning')->and($summary)->toContain($key);
})->with([
    'cookies not secure' => [['session.secure' => false], 'SESSION_SECURE_COOKIE'],
    'sessions not encrypted' => [['session.encrypt' => false], 'SESSION_ENCRYPT'],
    'plain http url' => [['app.url' => 'http://panel.example.com'], 'APP_URL'],
]);

it('is ok when everything is set', function () {
    expect(productionCheck())->toBe(['ok', 'Production settings look right']);
});

it('is ok outside production', function () {
    config(['app.env' => 'local', 'app.debug' => true, 'session.secure' => false]);

    expect(productionCheck()[0])->toBe('ok');
});

it('shows on the admin health page', function () {
    config(['app.env' => 'testing']);
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();

    $this->actingAs($admin)->get('/admin/health')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('report.checks', fn ($checks) => collect($checks)->contains('name', 'Production config')));
});

it("doesn't require trusted proxies, which Nginx and PHP-FPM alone don't need", function () {
    config(['trustedproxy.proxies' => null]);

    expect(productionCheck())->toBe(['ok', 'Production settings look right']);
});
