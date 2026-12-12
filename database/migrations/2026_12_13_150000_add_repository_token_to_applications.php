<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An access token for cloning a private repository over https (encrypted, write-only:
 * never sent to the browser). SSH (git@) addresses keep using the app's deploy key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->text('repository_token')->nullable()->after('repository_full_name');
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->dropColumn('repository_token');
        });
    }
};
