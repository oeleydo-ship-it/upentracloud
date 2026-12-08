<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Website uptime: one row per check of an app's address, and each domain's current state. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('uptime_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('domain_id')->constrained()->cascadeOnDelete();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->timestamp('checked_at');
            $table->boolean('up');
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->unsignedInteger('response_ms')->nullable();
            $table->string('error', 255)->nullable();

            $table->index(['domain_id', 'checked_at']);
            $table->index(['application_id', 'checked_at']);
            $table->index('checked_at');
        });

        Schema::table('domains', function (Blueprint $table) {
            $table->string('uptime_status', 10)->nullable()->after('certificate_expires_at');
            $table->timestamp('uptime_checked_at')->nullable()->after('uptime_status');
            $table->unsignedTinyInteger('uptime_failures')->default(0)->after('uptime_checked_at');
        });
    }

    public function down(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->dropColumn(['uptime_status', 'uptime_checked_at', 'uptime_failures']);
        });

        Schema::dropIfExists('uptime_checks');
    }
};
