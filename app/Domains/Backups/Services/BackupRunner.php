<?php

declare(strict_types=1);

namespace App\Domains\Backups\Services;

use App\Domains\Backups\Exceptions\StorageException;
use App\Domains\Backups\Models\Backup;
use App\Domains\Notifications\Enums\NotificationEvent;
use App\Domains\Notifications\Services\Notifier;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Exceptions\SshException;
use App\Domains\Teams\Models\Team;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;
use Throwable;

/**
 * Makes one backup: the server dumps, checks, encrypts and uploads (BackupScript); then the
 * panel checks the stored object itself (HEAD: same size, same MD5 when the ETag is one).
 * Only a verified upload is marked completed.
 */
final class BackupRunner
{
    public function __construct(
        private readonly SshService $ssh,
        private readonly S3Client $storage,
        private readonly Notifier $notifier,
    ) {}

    public function run(Backup $backup): void
    {
        $backup->loadMissing(['destination', 'server', 'database']);
        $backup->forceFill(['status' => 'running', 'started_at' => Date::now(), 'failure_reason' => null])->save();

        if ($backup->server->status !== ServerStatus::Ready) {
            $this->fail($backup, "Server {$backup->server->name} is not ready.");

            return;
        }

        $key = self::objectKey($backup);

        try {
            $result = $this->ssh->runScript($backup->server, BackupScript::backup($backup, $key), timeout: 3600);
        } catch (SshException|InvalidArgumentException $e) {
            $this->fail($backup, $e->getMessage());

            return;
        }

        $reported = self::parse($result->output, 'UPENTRA_BACKUP');

        if ($result->exitCode !== 0 || $reported === null || ! isset($reported['size'], $reported['sha256'], $reported['md5'])) {
            $this->fail($backup, self::errorFrom($result->output, 'The backup script failed on the server.'));

            return;
        }

        try {
            $stored = $this->storage->head($backup->destination, $key);
        } catch (StorageException $e) {
            $this->fail($backup, "Uploaded, but couldn't verify: {$e->getMessage()}", $key);

            return;
        }

        $size = (int) $reported['size'];
        $problem = match (true) {
            $stored === null => 'Verification failed: the uploaded object was not found in the bucket.',
            $stored['size'] !== $size => "Verification failed: the bucket holds {$stored['size']} bytes, the server sent {$size}.",
            $stored['etag'] !== null && preg_match('/^[a-f0-9]{32}$/', $stored['etag']) === 1 && $stored['etag'] !== $reported['md5'] => 'Verification failed: the stored object does not match the archive (MD5).',
            default => null,
        };

        if ($problem !== null) {
            $this->fail($backup, $problem, $key);

            return;
        }

        $backup->forceFill([
            'status' => 'completed',
            'storage_path' => $key,
            'size_bytes' => $size,
            'checksum_sha256' => $reported['sha256'],
            'verified_at' => Date::now(),
            'finished_at' => Date::now(),
        ])->save();
    }

    public static function objectKey(Backup $backup): string
    {
        $target = $backup->kind === 'files' ? 'files' : 'db-'.($backup->database?->name ?? 'unknown');
        $extension = $backup->kind === 'files' ? 'tar.gz' : 'sql.gz';

        return sprintf(
            'upentra/%s/%s/%s-%s.%s%s',
            $backup->server->ulid,
            $target,
            ($backup->started_at ?? Date::now())->utc()->format('Ymd-His'),
            $backup->ulid,
            $extension,
            $backup->encrypted ? '.enc' : '',
        );
    }

    /**
     * The key=value pairs of the last line starting with $marker.
     *
     * @return array<string, string>|null
     */
    public static function parse(string $output, string $marker): ?array
    {
        $found = null;
        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            if (str_starts_with($line, $marker.' ')) {
                $found = [];
                foreach (preg_split('/\s+/', trim(substr($line, strlen($marker)))) ?: [] as $pair) {
                    [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
                    $found[$k] = $v;
                }
            }
        }

        return $found;
    }

    /** The script's own UPENTRA_ERROR line, else the last output line, else the fallback. */
    public static function errorFrom(string $output, string $fallback): string
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $output) ?: [])));

        foreach (array_reverse($lines) as $line) {
            if (str_starts_with($line, 'UPENTRA_ERROR ')) {
                return ucfirst(substr($line, 14)).'.';
            }
        }

        $last = end($lines);

        return $last !== false ? mb_substr($last, 0, 480) : $fallback;
    }

    private function fail(Backup $backup, string $reason, ?string $key = null): void
    {
        $backup->forceFill([
            'status' => 'failed',
            'failure_reason' => mb_substr($reason, 0, 1000),
            'storage_path' => $key,
            'finished_at' => Date::now(),
        ])->save();

        // Best effort: a notification problem must not change the backup's outcome.
        try {
            $team = Team::query()->find($backup->team_id);
            if ($team !== null) {
                $this->notifier->send($team, NotificationEvent::BackupFailed, $backup);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
