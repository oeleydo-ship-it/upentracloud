<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cron jobs and workers are stored first, then pushed to the server. When the push
 * fails these mark the server as behind, so the page can offer a retry.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->timestamp('crontab_out_of_sync_at')->nullable();
            $table->timestamp('workers_out_of_sync_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn(['crontab_out_of_sync_at', 'workers_out_of_sync_at']);
        });
    }
};
