<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\Marketplace\Actions\SyncTemplates;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Adds the marketplace templates in database/templates/*.yaml that don't exist yet.
 * Safe to re-run: existing templates (maybe edited or retired by an admin) are left
 * alone, and every template must pass ComposeValidator.
 *
 * Unlike the deploy-time sync, seeding is strict: a bad template file fails the seed,
 * so CI and local setups catch it before it ships.
 */
class TemplateSeeder extends Seeder
{
    public function run(SyncTemplates $sync): void
    {
        $result = $sync->handle();

        if ($result['errors'] !== []) {
            $first = array_key_first($result['errors']);

            throw new RuntimeException("Template file {$first}: {$result['errors'][$first]}");
        }
    }
}
