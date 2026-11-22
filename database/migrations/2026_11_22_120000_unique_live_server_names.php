<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One live server per name per team, enforced by the database (a double-submitted
 * form must not create two VMs). Deleted servers free their name: the generated
 * column is NULL for them, and NULLs don't collide in a unique index.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->string('live_name', 63)->nullable()->storedAs('IF(deleted_at IS NULL, name, NULL)');
            $table->unique(['team_id', 'live_name']);
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropUnique(['team_id', 'live_name']);
            $table->dropColumn('live_name');
        });
    }
};
