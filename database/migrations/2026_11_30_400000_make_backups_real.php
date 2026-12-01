<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3: backups are dumped, encrypted, uploaded and verified for real. Rows the old
 * simulated job marked "completed" never had an archive, so they are marked failed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backups', function (Blueprint $table) {
            $table->string('kind', 20)->default('database');
            $table->string('checksum_sha256', 64)->nullable();
            $table->boolean('encrypted')->default(false);
            $table->timestamp('verified_at')->nullable();
            $table->string('restore_status', 20)->nullable();
            $table->string('restore_message', 500)->nullable();
            $table->timestamp('restored_at')->nullable();
        });

        Schema::table('backup_schedules', function (Blueprint $table) {
            $table->boolean('encrypt')->default(true);
        });

        Schema::table('backup_destinations', function (Blueprint $table) {
            $table->text('encryption_key')->nullable();
        });

        DB::table('backups')->where('status', 'completed')->whereNull('checksum_sha256')->update([
            'status' => 'failed',
            'failure_reason' => 'Recorded before real backups existed; nothing was uploaded.',
        ]);
        DB::table('backups')->whereNull('database_instance_id')->update(['kind' => 'files']);
    }

    public function down(): void
    {
        Schema::table('backup_destinations', function (Blueprint $table) {
            $table->dropColumn('encryption_key');
        });

        Schema::table('backup_schedules', function (Blueprint $table) {
            $table->dropColumn('encrypt');
        });

        Schema::table('backups', function (Blueprint $table) {
            $table->dropColumn(['kind', 'checksum_sha256', 'encrypted', 'verified_at', 'restore_status', 'restore_message', 'restored_at']);
        });
    }
};
