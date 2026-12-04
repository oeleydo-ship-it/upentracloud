<?php

declare(strict_types=1);

namespace App\Domains\Marketplace\Console;

use App\Domains\Marketplace\Actions\SyncTemplates;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

final class SyncTemplatesCommand extends Command
{
    protected $signature = 'upentra:sync-templates';

    protected $description = 'Add new marketplace templates from database/templates and update the ones no admin has edited';

    public function handle(SyncTemplates $sync): int
    {
        if (! Schema::hasTable('templates')) {
            $this->error('The templates table does not exist yet. Run `php artisan migrate --force` first.');

            return self::FAILURE;
        }

        $result = $sync->handle();

        foreach ($result['added'] as $slug) {
            $this->line("  <info>added</info> {$slug}");
        }

        foreach ($result['updated'] as $slug) {
            $this->line("  <info>updated</info> {$slug}");
        }

        foreach ($result['held'] as $slug) {
            $this->line("  <comment>held</comment> {$slug}: edited by an admin; apply the file update in Admin → Templates");
        }

        foreach ($result['errors'] as $file => $error) {
            $this->line("  <error>skipped</error> {$file}: {$error}");
        }

        $this->info(sprintf(
            'Marketplace: %d added, %d updated, %d held for review, %d unchanged, %d skipped with errors.',
            count($result['added']),
            count($result['updated']),
            count($result['held']),
            count($result['skipped']),
            count($result['errors']),
        ));

        return $result['errors'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
