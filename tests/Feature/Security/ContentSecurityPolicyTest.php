<?php

declare(strict_types=1);

use App\Http\Middleware\ContentSecurityPolicy;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Vite;
use Laravel\Horizon\Horizon;

beforeEach(fn () => config(['csp.mode' => 'report-only', 'csp.connect_src' => []]));

it('sends a report-only policy by default', function () {
    $response = $this->get('/login');

    $response->assertHeaderMissing('Content-Security-Policy');
    $policy = $response->headers->get('Content-Security-Policy-Report-Only');

    expect($policy)
        ->toContain("script-src 'self' 'nonce-")
        ->toContain("object-src 'none'")
        ->toContain("base-uri 'self'")
        ->toContain("frame-ancestors 'none'")
        ->toContain("form-action 'self' https://github.com https://checkout.stripe.com https://billing.stripe.com")
        ->toContain('report-uri /csp-report')
        ->not->toContain('unsafe-eval');
});

it('uses the same nonce in the page', function () {
    $response = $this->get('/login');

    preg_match("/'nonce-([^']+)'/", (string) $response->headers->get('Content-Security-Policy-Report-Only'), $m);

    expect($m[1] ?? '')->not->toBe('')
        ->and($response->getContent())->toContain('<script nonce="'.$m[1].'">')
        ->and($response->getContent())->toContain('<style nonce="'.$m[1].'">');
});

it('enforces when CSP_MODE is enforce', function () {
    config(['csp.mode' => 'enforce']);

    $this->get('/login')
        ->assertHeader('Content-Security-Policy')
        ->assertHeaderMissing('Content-Security-Policy-Report-Only');
});

it('sends nothing when off', function () {
    config(['csp.mode' => 'off']);

    $this->get('/login')
        ->assertHeaderMissing('Content-Security-Policy')
        ->assertHeaderMissing('Content-Security-Policy-Report-Only');
});

it('allows the Reverb socket', function () {
    config(['csp.connect_src' => ['wss://ws.example.com:443']]);

    expect(ContentSecurityPolicy::policy('n'))->toContain("connect-src 'self' wss://ws.example.com:443");
});

it('builds the Reverb socket from the frontend settings', function (string $scheme, string $expected) {
    $values = [
        'VITE_REVERB_HOST' => 'ws.example.com',
        'VITE_REVERB_PORT' => '443',
        'VITE_REVERB_SCHEME' => $scheme,
        'CSP_CONNECT_SRC' => 'https://extra.example.com',
    ];
    $saved = [$_ENV, $_SERVER];
    foreach ($values as $key => $value) {
        $_ENV[$key] = $_SERVER[$key] = $value;
    }

    try {
        $config = require config_path('csp.php');
    } finally {
        [$_ENV, $_SERVER] = $saved;
    }

    expect($config['connect_src'])->toBe([$expected, 'https://extra.example.com']);
})->with([
    'https' => ['https', 'wss://ws.example.com:443'],
    'http' => ['http', 'ws://ws.example.com:443'],
]);

it('allows the Vite dev server only while it runs', function () {
    // The base TestCase swaps in a fake Vite whose useHotFile() does nothing.
    $this->withVite();
    $hot = storage_path('framework/testing/hot-'.uniqid());
    file_put_contents($hot, 'http://localhost:5173');
    Vite::useHotFile($hot);

    try {
        $policy = ContentSecurityPolicy::policy('n');
    } finally {
        unlink($hot);
    }

    expect($policy)->toContain("script-src 'self' 'nonce-n' http://localhost:5173")
        ->toContain('ws://localhost:5173');

    Vite::useHotFile(storage_path('framework/testing/no-hot-file'));
    expect(ContentSecurityPolicy::policy('n'))->not->toContain('localhost:5173');
});

it('allows a dev server on an IPv6 address by scheme, which CSP sources can\'t name', function () {
    $this->withVite();
    $hot = storage_path('framework/testing/hot-'.uniqid());
    file_put_contents($hot, 'http://[::1]:5176');
    Vite::useHotFile($hot);

    try {
        $policy = ContentSecurityPolicy::policy('n');
    } finally {
        unlink($hot);
    }

    expect($policy)->toContain("script-src 'self' 'nonce-n' http:;")
        ->toContain('ws:')
        ->not->toContain('[::1]');
});

it('logs a report without its query string', function () {
    Log::spy();

    $this->postJson('/csp-report', ['csp-report' => [
        'document-uri' => 'https://app.test/x?token=abc',
        'violated-directive' => 'script-src',
        'blocked-uri' => 'https://evil.test/a.js?k=1#f',
    ]])->assertNoContent();

    Log::shouldHaveReceived('warning')->once()->with('CSP violation', [
        'directive' => 'script-src',
        'blocked' => 'https://evil.test/a.js',
        'document' => 'https://app.test/x',
    ]);
});

it('refuses oversized reports', function () {
    $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], str_repeat('x', 9000))
        ->assertStatus(413);
});

it('gives Horizon the same nonce', function () {
    $response = $this->get('/login');
    preg_match("/'nonce-([^']+)'/", (string) $response->headers->get('Content-Security-Policy-Report-Only'), $m);

    $attribute = (new ReflectionProperty(Horizon::class, 'nonceAttribute'))->getValue();

    expect($attribute)->toBe(' nonce="'.$m[1].'"');
});
