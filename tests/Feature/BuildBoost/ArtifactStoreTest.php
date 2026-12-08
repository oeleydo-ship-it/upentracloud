<?php

declare(strict_types=1);

use App\Domains\Backups\Services\S3Client;
use App\Domains\BuildBoost\Services\ArtifactStore;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;

it('presigns a URL exactly as the AWS SigV4 example does', function () {
    // AWS "Authenticating Requests: Using Query Parameters" worked example.
    $url = S3Client::presignUrl(
        'GET',
        'https://examplebucket.s3.amazonaws.com/test.txt',
        'us-east-1',
        'AKIAIOSFODNN7EXAMPLE',
        'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
        86400,
        CarbonImmutable::parse('2013-05-24 00:00:00', 'UTC'),
    );

    expect($url)->toBe('https://examplebucket.s3.amazonaws.com/test.txt'
        .'?X-Amz-Algorithm=AWS4-HMAC-SHA256'
        .'&X-Amz-Credential=AKIAIOSFODNN7EXAMPLE%2F20130524%2Fus-east-1%2Fs3%2Faws4_request'
        .'&X-Amz-Date=20130524T000000Z'
        .'&X-Amz-Expires=86400'
        .'&X-Amz-SignedHeaders=host'
        .'&X-Amz-Signature=aeeed9bbccd4d02ee5c0109b86d86835f995330da4c265957d157751f604d404');
});

function configureBucket(): void
{
    $settings = app(PlatformSettings::class);
    $admin = User::factory()->create();
    $settings->set(PlatformSettingKey::BuildBoostBucketEndpoint, 'https://acct.r2.cloudflarestorage.com', $admin);
    $settings->set(PlatformSettingKey::BuildBoostBucketRegion, 'auto', $admin);
    $settings->set(PlatformSettingKey::BuildBoostBucketName, 'upentra-builds', $admin);
    $settings->set(PlatformSettingKey::BuildBoostBucketKey, Crypt::encryptString('key-id'), $admin);
    $settings->set(PlatformSettingKey::BuildBoostBucketSecret, Crypt::encryptString('secret-key'), $admin);
}

it('is not configured until every bucket setting is set', function () {
    expect(app(ArtifactStore::class)->configured())->toBeFalse();

    configureBucket();

    expect(app(ArtifactStore::class)->configured())->toBeTrue();
});

it('gives 15-minute PUT and GET links on the platform bucket', function () {
    Date::setTestNow('2026-12-09 10:00:00');
    configureBucket();
    $store = app(ArtifactStore::class);

    $put = $store->putUrl('build-boost/T/M.tar.gz');
    $get = $store->getUrl('build-boost/T/M.tar.gz');

    expect($put)->toStartWith('https://acct.r2.cloudflarestorage.com/upentra-builds/build-boost/T/M.tar.gz?')
        ->toContain('X-Amz-Expires=900')
        ->toContain('X-Amz-Credential=key-id%2F20261209%2Fauto%2Fs3%2Faws4_request')
        ->and($get)->toContain('X-Amz-Expires=900')
        ->and($get)->not->toBe($put);
});

it('deletes an artifact from the bucket', function () {
    configureBucket();
    Http::fake(['acct.r2.cloudflarestorage.com/*' => Http::response('', 204)]);

    app(ArtifactStore::class)->delete('build-boost/T/M.tar.gz');

    Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
        && $request->url() === 'https://acct.r2.cloudflarestorage.com/upentra-builds/build-boost/T/M.tar.gz');
});
