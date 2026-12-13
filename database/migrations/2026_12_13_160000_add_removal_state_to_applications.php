<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A deleted app stays soft-deleted until its files, processes and databases are gone from
 * its server. When that clean-up fails, why and when is kept here so App Platform can show
 * it and offer a retry instead of silently leaving files behind.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->text('removal_error')->nullable()->after('deleted_at');
            $table->timestamp('removal_failed_at')->nullable()->after('removal_error');
            // Hostnames whose certificates go with the site; its domains are gone by then.
            $table->json('removal_certificates')->nullable()->after('removal_failed_at');
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->dropColumn(['removal_error', 'removal_failed_at', 'removal_certificates']);
        });
    }
};
