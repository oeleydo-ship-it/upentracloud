<?php

declare(strict_types=1);

use Database\Seeders\PlanSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Plans must exist wherever the app runs (every limit check needs Free), and production
 * doesn't run seeders. The seeder only adds missing plans, so admin edits are kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new PlanSeeder)->run();
    }

    public function down(): void
    {
        // Plans are product data from here on.
    }
};
