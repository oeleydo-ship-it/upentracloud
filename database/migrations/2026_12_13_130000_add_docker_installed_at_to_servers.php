<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When Docker Engine was found or installed on a server: shows the Docker item in the sidebar.
 * Provisioning has always installed Docker, so provisioned servers start with it set; the
 * server's Docker tab corrects it either way whenever it looks.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->timestamp('docker_installed_at')->nullable()->after('postgres_installed_at');
        });

        DB::table('servers')->whereNotNull('provisioned_at')->update(['docker_installed_at' => DB::raw('provisioned_at')]);
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn('docker_installed_at');
        });
    }
};
