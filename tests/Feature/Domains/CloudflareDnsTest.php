<?php

declare(strict_types=1);

use App\Domains\Domains\Drivers\CloudflareDns;
use App\Domains\Domains\Exceptions\DnsException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function cloudflare(): CloudflareDns
{
    return new CloudflareDns('cf-token', 'zone123');
}

it('creates an A record when there is none', function () {
    Http::fake([
        'api.cloudflare.com/client/v4/zones/zone123/dns_records?*' => Http::response(['success' => true, 'result' => []]),
        'api.cloudflare.com/client/v4/zones/zone123/dns_records' => Http::response(['success' => true, 'result' => ['id' => 'r1']]),
    ]);

    cloudflare()->upsertA('shop-abc123.upentra.app', '203.0.113.10');

    Http::assertSent(fn (Request $r) => $r->method() === 'GET' && $r->hasHeader('Authorization', 'Bearer cf-token')
        && str_contains($r->url(), 'type=A') && str_contains($r->url(), 'name=shop-abc123.upentra.app'));
    Http::assertSent(fn (Request $r) => $r->method() === 'POST'
        && $r->data() === ['type' => 'A', 'name' => 'shop-abc123.upentra.app', 'content' => '203.0.113.10', 'ttl' => 1, 'proxied' => false]);
});

it('updates the existing A record', function () {
    Http::fake([
        'api.cloudflare.com/client/v4/zones/zone123/dns_records?*' => Http::response(['success' => true, 'result' => [['id' => 'r9']]]),
        'api.cloudflare.com/client/v4/zones/zone123/dns_records/r9' => Http::response(['success' => true, 'result' => ['id' => 'r9']]),
    ]);

    cloudflare()->upsertA('shop-abc123.upentra.app', '203.0.113.11');

    Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/dns_records/r9') && $r['content'] === '203.0.113.11');
});

it('deletes A records by name', function () {
    Http::fake([
        'api.cloudflare.com/client/v4/zones/zone123/dns_records?*' => Http::response(['success' => true, 'result' => [['id' => 'r9']]]),
        'api.cloudflare.com/client/v4/zones/zone123/dns_records/r9' => Http::response(['success' => true, 'result' => ['id' => 'r9']]),
    ]);

    cloudflare()->delete('shop-abc123.upentra.app');

    Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/dns_records/r9'));
});

it('turns Cloudflare errors into a clear message', function () {
    Http::fake(['api.cloudflare.com/*' => Http::response(['success' => false, 'errors' => [['message' => 'Invalid zone']]], 400)]);

    cloudflare()->upsertA('shop.upentra.app', '203.0.113.10');
})->throws(DnsException::class, "Couldn't update DNS for shop.upentra.app. Try again in a minute.");
