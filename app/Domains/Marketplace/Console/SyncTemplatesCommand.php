<?php

declare(strict_types=1);

namespace App\Domains\Marketplace\Console;

use App\Domains\Marketplace\Actions\SyncTemplates;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

final class SyncTemplatesCommand extends Command
{
    protected $signature = 'upentra:sync-templates';

    protected $description = 'Add the marketplace templates from database/templates that are not in the database yet';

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

        foreach ($result['errors'] as $file => $error) {
            $this->line("  <error>skipped</error> {$file}: {$error}");
        }

        $this->info(sprintf(
            'Marketplace: %d added, %d already there, %d skipped with errors.',
            count($result['added']),
            count($result['skipped']),
            count($result['errors']),
        ));

        return $result['errors'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
