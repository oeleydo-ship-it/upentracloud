<?php

declare(strict_types=1);

namespace App\Domains\Backups\Services;

use App\Domains\Backups\Models\BackupDestination;
use InvalidArgumentException;

/**
 * Where a destination's objects live: the signing region and the URL of an object key.
 * AWS uses virtual-hosted URLs (path-style when the bucket has dots); R2, B2, Wasabi and
 * custom S3-compatible endpoints use path-style URLs.
 */
final class S3Location
{
    private function __construct(
        public readonly string $base,
        public readonly string $region,
        public readonly bool $pathStyle,
        public readonly string $bucket,
    ) {}

    public static function for(BackupDestination $destination): self
    {
        $bucket = $destination->bucket;
        $endpoint = $destination->endpoint !== null ? rtrim($destination->endpoint, '/') : null;
        $region = $destination->region !== null && $destination->region !== '' ? $destination->region : null;

        return match ($destination->driver) {
            's3' => $endpoint !== null
                ? new self($endpoint, $region ?? 'us-east-1', true, $bucket)
                : (str_contains($bucket, '.')
                    ? new self('https://s3.'.($region ?? 'us-east-1').'.amazonaws.com', $region ?? 'us-east-1', true, $bucket)
                    : new self("https://{$bucket}.s3.".($region ?? 'us-east-1').'.amazonaws.com', $region ?? 'us-east-1', false, $bucket)),
            'r2' => new self($endpoint ?? throw new InvalidArgumentException('An R2 destination needs its account endpoint.'), 'auto', true, $bucket),
            'b2' => new self(
                $endpoint ?? ($region !== null ? "https://s3.{$region}.backblazeb2.com" : throw new InvalidArgumentException('A B2 destination needs an endpoint or region.')),
                $region ?? self::b2Region($endpoint),
                true,
                $bucket,
            ),
            'wasabi' => new self(
                $endpoint ?? self::wasabiEndpoint($region ?? 'us-east-1'),
                $region ?? self::wasabiRegion($endpoint),
                true,
                $bucket,
            ),
            default => new self($endpoint ?? throw new InvalidArgumentException('A custom destination needs an endpoint.'), $region ?? 'us-east-1', true, $bucket),
        };
    }

    public function objectUrl(string $key): string
    {
        $path = implode('/', array_map(rawurlencode(...), explode('/', ltrim($key, '/'))));

        return $this->pathStyle
            ? "{$this->base}/".rawurlencode($this->bucket)."/{$path}"
            : "{$this->base}/{$path}";
    }

    public function host(): string
    {
        return (string) parse_url($this->base, PHP_URL_HOST);
    }

    /** Wasabi's S3 endpoint for a region: us-east-1 uses the bare s3.wasabisys.com host. */
    public static function wasabiEndpoint(string $region): string
    {
        return $region === 'us-east-1' ? 'https://s3.wasabisys.com' : "https://s3.{$region}.wasabisys.com";
    }

    /** "s3.eu-central-1.wasabisys.com" → "eu-central-1"; anything else → "us-east-1". */
    private static function wasabiRegion(?string $endpoint): string
    {
        $host = (string) parse_url((string) $endpoint, PHP_URL_HOST);

        return preg_match('/^s3\.([a-z0-9-]+)\.wasabisys\.com$/', $host, $m) === 1 ? $m[1] : 'us-east-1';
    }

    /** "s3.us-west-004.backblazeb2.com" → "us-west-004". */
    private static function b2Region(?string $endpoint): string
    {
        $host = (string) parse_url((string) $endpoint, PHP_URL_HOST);

        return preg_match('/^s3\.([a-z0-9-]+)\.backblazeb2\.com$/', $host, $m) === 1 ? $m[1] : 'us-east-1';
    }
}
