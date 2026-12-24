<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The database picked when a Git app is created: mysql, postgresql or none. It is created on the
 * app's first deploy. Null means automatic: worked out from the repository.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->string('database_choice', 12)->nullable()->after('detected_type');
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->dropColumn('database_choice');
        });
    }
};
