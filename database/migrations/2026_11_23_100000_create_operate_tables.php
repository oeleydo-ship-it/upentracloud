<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('database_instances', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->string('engine', 12);
            $table->string('name', 32);
            $table->timestamps();

            $table->unique(['server_id', 'engine', 'name']);
            $table->index('team_id');
        });

        Schema::create('database_users', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->string('engine', 12);
            $table->string('username', 32);
            $table->text('password');
            $table->timestamps();

            $table->unique(['server_id', 'engine', 'username']);
            $table->index('team_id');
        });

        Schema::create('database_user_grants', function (Blueprint $table) {
            $table->foreignId('database_user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('database_instance_id')->constrained()->cascadeOnDelete();

            $table->primary(['database_user_id', 'database_instance_id']);
        });

        Schema::create('cron_jobs', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->foreignId('application_id')->nullable()->constrained()->nullOnDelete();
            $table->string('command', 1000);
            $table->string('expression', 100);
            $table->string('description', 200)->nullable();
            $table->timestamps();

            $table->index('team_id');
        });

        Schema::create('workers', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->foreignId('application_id')->nullable()->constrained()->nullOnDelete();
            $table->string('command', 1000);
            $table->string('directory', 300);
            $table->unsignedTinyInteger('processes')->default(1);
            $table->timestamps();

            $table->index('team_id');
        });

        Schema::create('server_metric_rollups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->string('resolution', 3);
            $table->dateTime('bucket_at');
            $table->decimal('cpu_avg', 5, 2);
            $table->decimal('cpu_max', 5, 2);
            $table->unsignedInteger('memory_used_avg_mb');
            $table->unsignedInteger('memory_total_mb');
            $table->decimal('disk_used_gb', 10, 2);
            $table->decimal('disk_total_gb', 10, 2);
            $table->unsignedBigInteger('net_rx_bps');
            $table->unsignedBigInteger('net_tx_bps');

            $table->unique(['server_id', 'resolution', 'bucket_at']);
            $table->index(['resolution', 'bucket_at']);
        });

        Schema::create('notification_channels', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['team_id', 'type', 'user_id']);
        });

        Schema::create('notification_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('notification_channel_id')->constrained()->cascadeOnDelete();
            $table->string('event', 40);

            $table->unique(['notification_channel_id', 'event']);
        });

        Schema::table('servers', function (Blueprint $table) {
            $table->timestamp('unreachable_since')->nullable();
            $table->timestamp('postgres_installed_at')->nullable();
            $table->json('service_status')->nullable();
        });

        Schema::table('domains', function (Blueprint $table) {
            $table->timestamp('expiry_notified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->dropColumn('expiry_notified_at');
        });
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn(['unreachable_since', 'postgres_installed_at', 'service_status']);
        });
        Schema::dropIfExists('notification_subscriptions');
        Schema::dropIfExists('notification_channels');
        Schema::dropIfExists('server_metric_rollups');
        Schema::dropIfExists('workers');
        Schema::dropIfExists('cron_jobs');
        Schema::dropIfExists('database_user_grants');
        Schema::dropIfExists('database_users');
        Schema::dropIfExists('database_instances');
    }
};
