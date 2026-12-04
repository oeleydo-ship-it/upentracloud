<?php

declare(strict_types=1);

namespace App\Domains\Marketplace;

use App\Domains\Marketplace\Actions\SyncTemplates;
use App\Domains\Marketplace\Console\SmokeTestTemplatesCommand;
use App\Domains\Marketplace\Console\SyncTemplatesCommand;
use App\Domains\Shared\DomainServiceProvider;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\NoPendingMigrations;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class MarketplaceServiceProvider extends DomainServiceProvider
{
    public function boot(): void
    {
        parent::boot();

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->commands([SyncTemplatesCommand::class, SmokeTestTemplatesCommand::class]);

        // Every way Upentra is deployed (deploy/deploy.sh, Ploi/Forge, the cPanel zip, the /install
        // wizard) runs `migrate --force`, so new marketplace templates are added right after it, even
        // when there was nothing to migrate. Without this the marketplace stays empty in production.
        Event::listen(MigrationsEnded::class, function (MigrationsEnded $event): void {
            if ($event->method === 'up' && ! ($event->options['pretend'] ?? false)) {
                $this->syncTemplatesAfterMigrating();
            }
        });
        Event::listen(NoPendingMigrations::class, function (NoPendingMigrations $event): void {
            if ($event->method === 'up') {
                $this->syncTemplatesAfterMigrating();
            }
        });
    }

    private function syncTemplatesAfterMigrating(): void
    {
        if (! config('marketplace.sync_on_migrate') || ! Schema::hasTable('templates')) {
            return;
        }

        try {
            $result = $this->app->make(SyncTemplates::class)->handle();
        } catch (Throwable $e) {
            // Never fail a deploy over the marketplace; `upentra:sync-templates` shows the details.
            Log::error('Marketplace templates could not be synced after migrating.', ['exception' => $e]);

            return;
        }

        foreach ($result['errors'] as $file => $error) {
            Log::warning("Marketplace template {$file} was skipped: {$error}");
        }

        if ($result['added'] !== [] || $result['updated'] !== [] || $result['held'] !== []) {
            Log::info('Marketplace templates synced after migrating.', ['added' => $result['added'], 'updated' => $result['updated'], 'held' => $result['held']]);
        }
    }
}
