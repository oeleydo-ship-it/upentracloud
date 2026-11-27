<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ip_restrictions', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('ip_or_cidr', 64);
            $table->string('label', 100)->nullable();
            $table->timestamps();
            $table->index('team_id');
        });

        Schema::create('backup_destinations', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('driver', 32);
            $table->string('bucket', 120);
            $table->string('region', 64)->nullable();
            $table->string('endpoint', 255)->nullable();
            $table->text('credentials');
            $table->timestamps();
            $table->index('team_id');
        });

        Schema::create('backup_schedules', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('backup_destination_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->foreignId('database_instance_id')->nullable()->constrained()->nullOnDelete();
            $table->string('frequency', 32);
            $table->unsignedSmallInteger('retention_days')->default(14);
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_run_at')->nullable();
            $table->timestamps();
            $table->index(['team_id', 'is_active']);
        });

        Schema::create('backups', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('backup_schedule_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('backup_destination_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->foreignId('database_instance_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 32)->default('pending');
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->string('storage_path', 255)->nullable();
            $table->text('failure_reason')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['team_id', 'status']);
        });

        Schema::table('notification_channels', function (Blueprint $table): void {
            $table->foreignId('user_id')->nullable()->change();
            $table->text('config')->nullable()->after('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('notification_channels', function (Blueprint $table): void {
            $table->dropColumn('config');
        });

        Schema::dropIfExists('backups');
        Schema::dropIfExists('backup_schedules');
        Schema::dropIfExists('backup_destinations');
        Schema::dropIfExists('ip_restrictions');
    }
};
