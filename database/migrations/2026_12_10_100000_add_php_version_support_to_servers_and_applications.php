<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            if (! Schema::hasColumn('servers', 'php_inventory')) {
                $table->json('php_inventory')->nullable()->after('service_status');
            }
            if (! Schema::hasColumn('servers', 'php_inventory_at')) {
                $table->timestamp('php_inventory_at')->nullable()->after('php_inventory');
            }
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->dropColumn(['php_inventory', 'php_inventory_at']);
        });
    }
};
