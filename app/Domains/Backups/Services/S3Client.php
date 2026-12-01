<?php

declare(strict_types=1);

namespace App\Domains\Backups\Services;

use App\Domains\Backups\Exceptions\StorageException;
use App\Domains\Backups\Models\BackupDestination;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;

/**
 * The few S3 calls the panel makes itself (HEAD, PUT of a small object, DELETE), signed
 * with AWS Signature Version 4. Works with AWS S3, Cloudflare R2, Backblaze B2 and other
 * S3-compatible stores. Large archives are uploaded by the server, not through here.
 */
final class S3Client
{
    public function __construct(private readonly EndpointGuard $guard) {}

    /**
     * @return array{size: int|null, etag: string|null}|null null when the object doesn't exist
     *
     * @throws StorageException
     */
    public function head(BackupDestination $destination, string $key): ?array
    {
        $response = $this->send($destination, 'HEAD', $key);

        if ($response->status() === 404) {
            return null;
        }
        $this->ensureOk($response, 'HEAD');

        $length = $response->header('Content-Length');

        return [
            'size' => $length !== '' ? (int) $length : null,
            'etag' => $response->header('ETag') !== '' ? trim($response->header('ETag'), '"') : null,
        ];
    }

    /** @throws StorageException */
    public function put(BackupDestination $destination, string $key, string $body): void
    {
        $this->ensureOk($this->send($destination, 'PUT', $key, $body), 'PUT');
    }

    /** Deleting an object that is already gone counts as success. @throws StorageException */
    public function delete(BackupDestination $destination, string $key): void
    {
        $response = $this->send($destination, 'DELETE', $key);
        if ($response->status() !== 404) {
            $this->ensureOk($response, 'DELETE');
        }
    }

    /** @throws StorageException */
    private function send(BackupDestination $destination, string $method, string $key, string $body = ''): Response
    {
        try {
            $location = S3Location::for($destination);
        } catch (\InvalidArgumentException $e) {
            throw new StorageException($e->getMessage(), previous: $e);
        }

        $url = $location->objectUrl($key);
        if (($problem = $this->guard->problem($url)) !== null) {
            throw new StorageException($problem);
        }

        $headers = $this->sign($destination, $location, $method, $url, $body);

        try {
            return Http::timeout(20)->withHeaders($headers)->withBody($body, 'application/octet-stream')
                ->withOptions(['allow_redirects' => false])
                ->send($method, $url);
        } catch (ConnectionException $e) {
            throw new StorageException("Couldn't reach {$location->host()}: {$e->getMessage()}", previous: $e);
        }
    }

    /**
     * @return array<string, string>
     */
    private function sign(BackupDestination $destination, S3Location $location, string $method, string $url, string $body): array
    {
        $credentials = $destination->credentials;
        $accessKey = (string) ($credentials['access_key'] ?? '');
        $secretKey = (string) ($credentials['secret_key'] ?? '');

        $now = Date::now()->utc();
        $amzDate = $now->format('Ymd\THis\Z');
        $day = $now->format('Ymd');
        $payloadHash = hash('sha256', $body);
        $host = (string) parse_url($url, PHP_URL_HOST);
        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '/');

        $canonicalHeaders = "host:{$host}\nx-amz-content-sha256:{$payloadHash}\nx-amz-date:{$amzDate}\n";
        $signedHeaders = 'host;x-amz-content-sha256;x-amz-date';
        $canonicalRequest = implode("\n", [$method, $path, '', $canonicalHeaders, $signedHeaders, $payloadHash]);

        $scope = "{$day}/{$location->region}/s3/aws4_request";
        $stringToSign = implode("\n", ['AWS4-HMAC-SHA256', $amzDate, $scope, hash('sha256', $canonicalRequest)]);

        $key = hash_hmac('sha256', $day, 'AWS4'.$secretKey, true);
        $key = hash_hmac('sha256', $location->region, $key, true);
        $key = hash_hmac('sha256', 's3', $key, true);
        $key = hash_hmac('sha256', 'aws4_request', $key, true);
        $signature = hash_hmac('sha256', $stringToSign, $key);

        return [
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date' => $amzDate,
            'Authorization' => "AWS4-HMAC-SHA256 Credential={$accessKey}/{$scope}, SignedHeaders={$signedHeaders}, Signature={$signature}",
        ];
    }

    /** @throws StorageException */
    private function ensureOk(Response $response, string $method): void
    {
        if ($response->successful()) {
            return;
        }

        $code = preg_match('/<Code>([^<]+)<\/Code>/', $response->body(), $m) === 1 ? " ({$m[1]})" : '';

        throw new StorageException("Storage rejected {$method} with HTTP {$response->status()}{$code}.");
    }
}
