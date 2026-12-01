<?php

declare(strict_types=1);

namespace App\Domains\Backups\Services;

use App\Domains\Backups\Models\Backup;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Exceptions\SshException;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;

/**
 * Restores a verified backup on its server: download, sha256 check against the verified
 * checksum, decrypt, then import the database or unpack files into a separate directory.
 */
final class BackupRestorer
{
    public function __construct(private readonly SshService $ssh) {}

    public static function canRestore(Backup $backup): bool
    {
        return $backup->status === 'completed' && $backup->verified_at !== null
            && $backup->checksum_sha256 !== null && $backup->storage_path !== null
            && ($backup->kind === 'files' || $backup->database_instance_id !== null);
    }

    public function restore(Backup $backup): void
    {
        $backup->loadMissing(['destination', 'server', 'database']);

        if (! self::canRestore($backup)) {
            $this->finish($backup, 'failed', 'Only verified backups can be restored.');

            return;
        }

        if ($backup->server->status !== ServerStatus::Ready) {
            $this->finish($backup, 'failed', "Server {$backup->server->name} is not ready.");

            return;
        }

        $backup->forceFill(['restore_status' => 'running', 'restore_message' => null])->save();

        try {
            $result = $this->ssh->runScript($backup->server, BackupScript::restore($backup), timeout: 3600);
        } catch (SshException|InvalidArgumentException $e) {
            $this->finish($backup, 'failed', $e->getMessage());

            return;
        }

        $done = BackupRunner::parse($result->output, 'UPENTRA_RESTORE');

        if ($result->exitCode !== 0 || $done === null) {
            $this->finish($backup, 'failed', BackupRunner::errorFrom($result->output, 'The restore failed on the server.'));

            return;
        }

        $this->finish($backup, 'completed', isset($done['files'])
            ? "Files unpacked to {$done['files']} on {$backup->server->name}. Live files were not touched."
            : "Database {$backup->database?->name} restored.");
    }

    private function finish(Backup $backup, string $status, string $message): void
    {
        $backup->forceFill([
            'restore_status' => $status,
            'restore_message' => mb_substr($message, 0, 500),
            'restored_at' => $status === 'completed' ? Date::now() : $backup->restored_at,
        ])->save();
    }
}
