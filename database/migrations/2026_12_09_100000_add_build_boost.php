<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Build boost: temporary build machines (docs/superpowers/specs/2026-12-08-build-boost-design.md). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->boolean('build_boost')->default(false)->after('priority_support');
            $table->unsignedInteger('build_boost_free_minutes')->default(0)->after('build_boost');
        });

        Schema::table('applications', function (Blueprint $table) {
            $table->string('build_boost', 8)->nullable()->after('build_command');
        });

        Schema::table('deployments', function (Blueprint $table) {
            $table->string('build_boost', 8)->nullable()->after('color');
        });

        Schema::table('servers', function (Blueprint $table) {
            $table->string('os_version', 16)->nullable()->after('ssh_port');
            $table->string('arch', 16)->nullable()->after('os_version');
        });

        Schema::create('build_machines', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('deployment_id')->nullable()->constrained()->nullOnDelete();
            $table->string('provider_type', 32);
            $table->foreignId('provider_account_id')->nullable()->constrained()->nullOnDelete();
            $table->string('provider_server_id')->nullable();
            $table->string('region', 64);
            $table->string('size', 8);
            $table->string('status', 16);
            $table->string('outcome', 24)->nullable();
            $table->string('ipv4', 45)->nullable();
            $table->text('private_key')->nullable();
            $table->string('host_key_fingerprint')->nullable();
            $table->unsignedInteger('price_units_per_minute');
            $table->string('artifact_key')->nullable();
            $table->timestamp('ready_at')->nullable();
            $table->timestamp('destroyed_at')->nullable();
            $table->timestamp('billed_at')->nullable();
            $table->boolean('reaped')->default(false);
            $table->timestamps();
            $table->index('status');
            $table->index(['team_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('build_machines');

        Schema::table('servers', fn (Blueprint $table) => $table->dropColumn(['os_version', 'arch']));
        Schema::table('deployments', fn (Blueprint $table) => $table->dropColumn('build_boost'));
        Schema::table('applications', fn (Blueprint $table) => $table->dropColumn('build_boost'));
        Schema::table('plans', fn (Blueprint $table) => $table->dropColumn(['build_boost', 'build_boost_free_minutes']));
    }
};
