<?php

declare(strict_types=1);

use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\WordPressSecurity\Intel\WordfenceFeed;
use App\Domains\WordPressSecurity\Jobs\SyncWordfenceFeed;
use App\Domains\WordPressSecurity\Models\WpVulnerability;
use App\Domains\WordPressSecurity\Models\WpVulnerabilitySoftware;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

function wordfenceRecords(): array
{
    return [
        '11111111-1111-1111-1111-111111111111' => [
            'id' => '11111111-1111-1111-1111-111111111111',
            'title' => 'Contact Form 7 <= 5.3.1 - Unrestricted File Upload',
            'software' => [[
                'type' => 'plugin', 'name' => 'Contact Form 7', 'slug' => 'contact-form-7',
                'affected_versions' => ['* - 5.3.1' => ['from_version' => '*', 'from_inclusive' => true, 'to_version' => '5.3.1', 'to_inclusive' => true]],
                'patched' => true, 'patched_versions' => ['5.3.2'], 'remediation' => 'Update to version 5.3.2, or a newer patched version',
            ]],
            'informational' => false,
            'description' => 'Allows file upload.',
            'references' => ['https://www.wordfence.com/threat-intel/vulnerabilities/id/11111111-1111-1111-1111-111111111111'],
            'cvss' => ['vector' => 'CVSS:3.1/AV:N', 'score' => 8.1, 'rating' => 'High'],
            'cve' => 'CVE-2020-35489',
            'cve_link' => 'https://www.cve.org/CVERecord?id=CVE-2020-35489',
            'published' => '2020-12-17 00:00:00',
            'updated' => '2023-01-01 10:00:00',
            'copyrights' => ['mitre' => ['notice' => 'Copyright 1999-2022 The MITRE Corporation']],
        ],
        '22222222-2222-2222-2222-222222222222' => [
            'id' => '22222222-2222-2222-2222-222222222222',
            'title' => 'Some theme - informational',
            'software' => [[
                'type' => 'theme', 'name' => 'Some Theme', 'slug' => 'some-theme',
                'affected_versions' => ['*' => ['from_version' => '*', 'from_inclusive' => true, 'to_version' => '*', 'to_inclusive' => true]],
                'patched' => false, 'patched_versions' => [], 'remediation' => 'No known patch',
            ]],
            'informational' => true,
            'description' => 'Minor.',
            'references' => [],
            'cvss' => null,
            'cve' => null,
            'published' => null,
            'updated' => null,
        ],
    ];
}

function saveWordfenceKey(string $key = 'wf-test-key'): void
{
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();
    app(PlatformSettings::class)->set(PlatformSettingKey::WordfenceApiKey, Crypt::encryptString($key), $admin);
}

it('stores advisories and software rows from the feed', function () {
    saveWordfenceKey();
    Http::fake([WordfenceFeed::URL => Http::response(json_encode(wordfenceRecords()))]);

    expect(app(WordfenceFeed::class)->sync())->toBe(2);

    $cf7 = WpVulnerability::query()->findOrFail('11111111-1111-1111-1111-111111111111');
    expect($cf7->cve)->toBe('CVE-2020-35489')
        ->and($cf7->cvss_rating)->toBe('High')
        ->and((float) $cf7->cvss_score)->toBe(8.1)
        ->and($cf7->informational)->toBeFalse();

    $software = WpVulnerabilitySoftware::query()->where('slug', 'contact-form-7')->sole();
    expect($software->type)->toBe('plugin')
        ->and($software->patched_versions)->toBe(['5.3.2'])
        ->and($software->affected_versions['* - 5.3.1']['to_version'])->toBe('5.3.1')
        ->and(app(PlatformSettings::class)->get(PlatformSettingKey::WordfenceSyncCount))->toBe(2);
});

it('sends the key as a bearer token', function () {
    saveWordfenceKey('secret-key-123');
    Http::fake([WordfenceFeed::URL => Http::response('{}')]);

    app(WordfenceFeed::class)->sync();

    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer secret-key-123'));
});

it('removes advisories that left the feed', function () {
    saveWordfenceKey();
    Http::fake([WordfenceFeed::URL => Http::sequence()
        ->push(json_encode(wordfenceRecords()))
        ->push(json_encode(array_slice(wordfenceRecords(), 0, 1, true)))]);

    app(WordfenceFeed::class)->sync();
    app(WordfenceFeed::class)->sync();

    expect(WpVulnerability::query()->pluck('uuid')->all())->toBe(['11111111-1111-1111-1111-111111111111'])
        ->and(WpVulnerabilitySoftware::query()->where('slug', 'some-theme')->exists())->toBeFalse();
});

it('keeps existing data and records the error when the key is rejected', function () {
    saveWordfenceKey();
    Http::fake([WordfenceFeed::URL => Http::sequence()
        ->push(json_encode(wordfenceRecords()))
        ->push('Unauthorized', 401)]);

    app(WordfenceFeed::class)->sync();
    (new SyncWordfenceFeed)->handle(app(WordfenceFeed::class), app(PlatformSettings::class));

    expect(WpVulnerability::query()->count())->toBe(2)
        ->and(app(PlatformSettings::class)->get(PlatformSettingKey::WordfenceSyncError))->toBe('The Wordfence API key was rejected.');
});

it('does nothing without an API key', function () {
    Http::fake();

    (new SyncWordfenceFeed)->handle(app(WordfenceFeed::class), app(PlatformSettings::class));

    Http::assertNothingSent();
    expect(app(PlatformSettings::class)->get(PlatformSettingKey::WordfenceSyncError))->toBe('Add a Wordfence API key to download vulnerability data.');
});

it('saves the key encrypted and never sends it back to the admin page', function () {
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();

    $this->actingAs($admin)->put('/admin/settings/wordfence', ['api_key' => 'my-wordfence-key'])->assertRedirect();

    $stored = app(PlatformSettings::class)->get(PlatformSettingKey::WordfenceApiKey);
    expect($stored)->not->toBe('my-wordfence-key')
        ->and(Crypt::decryptString($stored))->toBe('my-wordfence-key');

    $this->actingAs($admin)->get('/admin/settings')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('wordfence.hasKey', true)
        ->etc());
    expect($this->actingAs($admin)->get('/admin/settings')->getContent())->not->toContain('my-wordfence-key');
});

it('lets only super admins set the key or sync', function () {
    $user = User::factory()->withPersonalTeam()->create();

    $this->actingAs($user)->put('/admin/settings/wordfence', ['api_key' => 'x'])->assertForbidden();
    $this->actingAs($user)->post('/admin/settings/wordfence/sync')->assertForbidden();
});

it('keeps only https links from the feed', function () {
    saveWordfenceKey();
    $records = wordfenceRecords();
    $id = '11111111-1111-1111-1111-111111111111';
    $records[$id]['references'] = ['javascript:alert(1)', 'http://plain.example', 'https://ok.example/a'];
    $records[$id]['cve_link'] = 'javascript:alert(1)';
    Http::fake([WordfenceFeed::URL => Http::response(json_encode($records))]);

    app(WordfenceFeed::class)->sync();

    $advisory = WpVulnerability::query()->findOrFail($id);
    expect($advisory->references)->toBe(['https://ok.example/a'])
        ->and($advisory->cve_link)->toBeNull();
});
