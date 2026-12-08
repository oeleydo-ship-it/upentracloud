<?php

declare(strict_types=1);

namespace App\Domains\Platform\Console;

use App\Domains\BuildBoost\Models\BuildMachine;
use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Models\EnvironmentVariable;
use App\Domains\Backups\Models\BackupDestination;
use App\Domains\Databases\Models\DatabaseUser;
use App\Domains\Marketplace\Models\TemplateInstall;
use App\Domains\Notifications\Models\NotificationChannel;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Servers\Models\SshKey;
use App\Domains\SourceControl\Models\SourceControlAccount;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * After APP_KEY is rotated (old key in APP_PREVIOUS_KEYS), re-saves every encrypted column
 * under the new key so the old one can be dropped. Writes go straight to the table: no
 * casts, events or updated_at. A row that won't decrypt is left as it is and reported.
 * Values are never printed. See docs/install/key-rotation.md.
 */
final class ReencryptSecretsCommand extends Command
{
    /**
     * Every encrypted column, and how it's stored: 'string' for Laravel's encrypted casts,
     * 'serialized' for Fortify's encrypt() calls. A test fails when a new cast is missing here.
     *
     * @var array<class-string<Model>, array<string, 'string'|'serialized'>>
     */
    public const COLUMNS = [
        Application::class => ['webhook_secret' => 'string', 'deploy_key_private' => 'string', 'horizon_password' => 'string', 'pulse_password' => 'string'],
        EnvironmentVariable::class => ['value' => 'string'],
        BuildMachine::class => ['private_key' => 'string'],
        BackupDestination::class => ['credentials' => 'string', 'encryption_key' => 'string'],
        DatabaseUser::class => ['password' => 'string'],
        TemplateInstall::class => ['admin_login' => 'string'],
        NotificationChannel::class => ['config' => 'string'],
        ProviderAccount::class => ['credentials' => 'string'],
        SshKey::class => ['private_key' => 'string'],
        SourceControlAccount::class => ['token' => 'string'],
        User::class => ['two_factor_secret' => 'serialized', 'two_factor_recovery_codes' => 'serialized'],
    ];

    protected $signature = 'upentra:reencrypt-secrets {--dry-run : Check every value decrypts, without writing}';

    protected $description = 'Re-encrypt every stored secret under the current APP_KEY';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $done = 0;
        /** @var list<string> $failed */
        $failed = [];

        foreach (self::COLUMNS as $class => $columns) {
            $table = (new $class)->getTable();

            DB::table($table)->select(['id', ...array_keys($columns)])->orderBy('id')
                ->chunkById(200, function ($rows) use ($table, $columns, $class, $dryRun, &$done, &$failed) {
                    foreach ($rows as $row) {
                        $changes = [];

                        try {
                            foreach ($columns as $column => $storage) {
                                $raw = $row->{$column};
                                if ($raw === null || $raw === '') {
                                    continue;
                                }
                                $changes[$column] = $storage === 'serialized'
                                    ? Crypt::encrypt(Crypt::decrypt($raw))
                                    : Crypt::encryptString(Crypt::decryptString($raw));
                            }
                        } catch (DecryptException) {
                            $failed[] = class_basename($class).' #'.$row->id;

                            continue;
                        }

                        if ($changes === []) {
                            continue;
                        }
                        if (! $dryRun) {
                            DB::table($table)->where('id', $row->id)->update($changes);
                        }
                        $done++;
                    }
                });
        }

        $this->info(($dryRun ? 'Would re-encrypt' : 'Re-encrypted')." {$done} rows.");

        if ($failed !== []) {
            $this->error(count($failed).' rows could not be decrypted with APP_KEY or APP_PREVIOUS_KEYS and were left unchanged: '.implode(', ', $failed));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
