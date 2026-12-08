<?php

declare(strict_types=1);

namespace App\Domains\BuildBoost\Services;

use App\Domains\Backups\Exceptions\StorageException;
use App\Domains\Backups\Models\BackupDestination;
use App\Domains\Backups\Services\S3Client;
use App\Domains\Billing\BillingServiceProvider;
use App\Domains\BuildBoost\Models\BuildMachine;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use LogicException;

/**
 * The platform's S3-compatible bucket that boosted builds travel through: the build machine
 * PUTs the archive and the customer's server GETs it, each with a short-lived presigned URL,
 * so neither needs credentials or SSH access to the other.
 */
final class ArtifactStore
{
    /** Presigned URLs live this long. */
    public const URL_SECONDS = 900;

    public function __construct(
        private readonly PlatformSettings $settings,
        private readonly S3Client $s3,
    ) {}

    public function configured(): bool
    {
        return $this->destination() !== null;
    }

    public function keyFor(BuildMachine $machine): string
    {
        $team = $machine->team ?? throw new LogicException('A build machine always belongs to a team.');

        return "build-boost/{$team->ulid}/{$machine->ulid}.tar.gz";
    }

    /** @throws StorageException */
    public function putUrl(string $key): string
    {
        return $this->s3->presign($this->required(), 'PUT', $key, self::URL_SECONDS);
    }

    /** @throws StorageException */
    public function getUrl(string $key): string
    {
        return $this->s3->presign($this->required(), 'GET', $key, self::URL_SECONDS);
    }

    /** @throws StorageException */
    public function delete(string $key): void
    {
        $this->s3->delete($this->required(), $key);
    }

    /** A small PUT and DELETE, for the admin's "Test bucket" button. @throws StorageException */
    public function test(): void
    {
        $key = 'build-boost/.upentra-test';
        $this->s3->put($this->required(), $key, 'ok');
        $this->s3->delete($this->required(), $key);
    }

    /** @throws StorageException */
    private function required(): BackupDestination
    {
        return $this->destination() ?? throw new StorageException("The Build boost bucket isn't configured.");
    }

    /** An unsaved destination built from the platform settings, or null while any is missing. */
    private function destination(): ?BackupDestination
    {
        $text = fn (PlatformSettingKey $key): ?string => is_string($value = $this->settings->get($key)) && trim($value) !== '' ? trim($value) : null;

        $endpoint = $text(PlatformSettingKey::BuildBoostBucketEndpoint);
        $region = $text(PlatformSettingKey::BuildBoostBucketRegion);
        $bucket = $text(PlatformSettingKey::BuildBoostBucketName);
        $key = BillingServiceProvider::decryptSetting($this->settings->get(PlatformSettingKey::BuildBoostBucketKey));
        $secret = BillingServiceProvider::decryptSetting($this->settings->get(PlatformSettingKey::BuildBoostBucketSecret));

        if ($endpoint === null || $region === null || $bucket === null || $key === null || $secret === null) {
            return null;
        }

        return new BackupDestination([
            'name' => 'Build boost',
            'driver' => 'custom',
            'bucket' => $bucket,
            'region' => $region,
            'endpoint' => $endpoint,
            'credentials' => ['access_key' => $key, 'secret_key' => $secret],
        ]);
    }
}
