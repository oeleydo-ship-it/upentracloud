<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Intel;

use App\Domains\Billing\BillingServiceProvider;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\WordPressSecurity\Exceptions\WordfenceFeedFailed;
use App\Domains\WordPressSecurity\Models\WpVulnerability;
use App\Domains\WordPressSecurity\Models\WpVulnerabilitySoftware;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;
use UnexpectedValueException;

/**
 * Downloads the Wordfence Intelligence v3 production feed and mirrors it into
 * wp_vulnerabilities / wp_vulnerability_software. The download streams to a temp file and
 * FeedRecordSplitter decodes one record at a time, so the whole feed is never in memory.
 * On any failure the previous data is kept.
 */
final class WordfenceFeed
{
    public const URL = 'https://www.wordfence.com/api/intelligence/v3/vulnerabilities/production';

    private const CHUNK = 500;

    public function __construct(private readonly PlatformSettings $settings) {}

    public function hasKey(): bool
    {
        return $this->key() !== null;
    }

    /** Whether any advisory data has been synced, i.e. scans can match versions. */
    public static function ready(): bool
    {
        return WpVulnerability::query()->exists();
    }

    /**
     * @return int how many advisories the feed holds
     *
     * @throws WordfenceFeedFailed
     */
    public function sync(): int
    {
        $key = $this->key() ?? throw new WordfenceFeedFailed('Add a Wordfence API key to download vulnerability data.');
        $path = tempnam(sys_get_temp_dir(), 'wordfence');

        try {
            try {
                $response = Http::withToken($key)->accept('application/json')->timeout(300)->sink($path)->get(self::URL);
            } catch (ConnectionException) {
                throw new WordfenceFeedFailed("Wordfence's feed could not be reached.");
            }

            match (true) {
                in_array($response->status(), [401, 403], true) => throw new WordfenceFeedFailed('The Wordfence API key was rejected.'),
                $response->status() === 429 => throw new WordfenceFeedFailed('Wordfence is rate-limiting requests; the next sync will retry.'),
                ! $response->successful() => throw new WordfenceFeedFailed("Wordfence's feed could not be downloaded (HTTP {$response->status()})."),
                default => null,
            };

            $count = $this->import($path);
        } finally {
            @unlink($path);
        }

        $this->settings->record(PlatformSettingKey::WordfenceSyncCount, $count);
        $this->settings->record(PlatformSettingKey::WordfenceSyncedAt, Date::now()->toIso8601String());
        $this->settings->record(PlatformSettingKey::WordfenceSyncError, '');

        return $count;
    }

    private function import(string $path): int
    {
        $syncedAt = Date::now();
        $batch = [];
        $count = 0;
        /** @var array<string, true> $seen */
        $seen = [];

        try {
            foreach ((new FeedRecordSplitter)->records($path) as $uuid => $record) {
                $batch[$uuid] = $record;
                $seen[$uuid] = true;
                $count++;

                if (count($batch) >= self::CHUNK) {
                    $this->store($batch, $syncedAt);
                    $batch = [];
                }
            }
        } catch (UnexpectedValueException) {
            throw new WordfenceFeedFailed("Wordfence's feed was not in the expected format.");
        }

        $this->store($batch, $syncedAt);

        // Anything not in this download has left the feed.
        $gone = array_values(array_diff(WpVulnerability::query()->pluck('uuid')->all(), array_keys($seen)));
        foreach (array_chunk($gone, 1000) as $uuids) {
            WpVulnerability::query()->whereIn('uuid', $uuids)->delete();
        }

        return $count;
    }

    /** @param  array<string, array<string, mixed>>  $records */
    private function store(array $records, \DateTimeInterface $syncedAt): void
    {
        if ($records === []) {
            return;
        }

        $vulnerabilities = [];
        $software = [];

        foreach ($records as $uuid => $record) {
            if (preg_match('/^[0-9a-f-]{36}$/i', (string) $uuid) !== 1) {
                continue;
            }

            $cvss = is_array($record['cvss'] ?? null) ? $record['cvss'] : [];
            $vulnerabilities[] = [
                'uuid' => $uuid,
                'title' => mb_substr((string) ($record['title'] ?? 'Untitled advisory'), 0, 500),
                'description' => isset($record['description']) ? (string) $record['description'] : null,
                'cve' => isset($record['cve']) ? mb_substr((string) $record['cve'], 0, 40) : null,
                'cve_link' => self::httpsUrl($record['cve_link'] ?? null),
                'cvss_score' => isset($cvss['score']) && is_numeric($cvss['score']) ? (float) $cvss['score'] : null,
                'cvss_rating' => isset($cvss['rating']) ? mb_substr((string) $cvss['rating'], 0, 10) : null,
                'cvss_vector' => isset($cvss['vector']) ? mb_substr((string) $cvss['vector'], 0, 120) : null,
                'references' => json_encode(array_values(array_filter(array_map(self::httpsUrl(...), (array) ($record['references'] ?? []))))),
                'informational' => (bool) ($record['informational'] ?? false),
                'copyright' => json_encode(self::notices($record['copyrights'] ?? null)),
                'published_at' => self::date($record['published'] ?? null),
                'source_updated_at' => self::date($record['updated'] ?? null),
                'synced_at' => $syncedAt,
            ];

            foreach ((array) ($record['software'] ?? []) as $item) {
                if (! is_array($item) || ! in_array($item['type'] ?? null, ['core', 'plugin', 'theme'], true) || ! is_string($item['slug'] ?? null)) {
                    continue;
                }

                $software[] = [
                    'vulnerability_uuid' => $uuid,
                    'type' => $item['type'],
                    'slug' => mb_substr($item['slug'], 0, 191),
                    'name' => isset($item['name']) ? mb_substr((string) $item['name'], 0, 255) : null,
                    'affected_versions' => json_encode(is_array($item['affected_versions'] ?? null) ? $item['affected_versions'] : []),
                    'patched_versions' => json_encode(array_values(array_filter((array) ($item['patched_versions'] ?? []), 'is_string'))),
                    'remediation' => isset($item['remediation']) ? mb_substr((string) $item['remediation'], 0, 500) : null,
                ];
            }
        }

        DB::transaction(function () use ($vulnerabilities, $software): void {
            $uuids = array_column($vulnerabilities, 'uuid');
            WpVulnerability::query()->upsert($vulnerabilities, ['uuid'], array_keys($vulnerabilities[0] ?? ['uuid' => null]));
            WpVulnerabilitySoftware::query()->whereIn('vulnerability_uuid', $uuids)->delete();
            foreach (array_chunk($software, 1000) as $rows) {
                WpVulnerabilitySoftware::query()->insert($rows);
            }
        });
    }

    /**
     * The copyright notices the feed's licence asks us to show with the record.
     *
     * @return array<string, string>
     */
    private static function notices(mixed $copyrights): array
    {
        $notices = [];
        foreach (is_array($copyrights) ? $copyrights : [] as $holder => $details) {
            if (is_array($details) && is_string($details['notice'] ?? null)) {
                $notices[(string) $holder] = $details['notice'];
            }
        }

        return $notices;
    }

    private static function date(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return Date::createFromFormat('Y-m-d H:i:s', $value, 'UTC')?->toDateTimeString();
        } catch (Throwable) {
            return null;
        }
    }

    private function key(): ?string
    {
        $key = BillingServiceProvider::decryptSetting($this->settings->get(PlatformSettingKey::WordfenceApiKey));

        return is_string($key) && trim($key) !== '' ? trim($key) : null;
    }

    /** Links from the feed end up in href attributes: only https, and only of a sane length. */
    private static function httpsUrl(mixed $url): ?string
    {
        return is_string($url) && str_starts_with($url, 'https://') && strlen($url) <= 255 && filter_var($url, FILTER_VALIDATE_URL) !== false ? $url : null;
    }
}
