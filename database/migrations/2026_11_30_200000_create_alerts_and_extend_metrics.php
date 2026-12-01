<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 monitoring: more agent fields, per-server alert rules and alerts. The new
 * metric columns are nullable because agents that are not updated yet don't send them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('server_metrics', function (Blueprint $table) {
            $table->decimal('load5', 8, 2)->nullable();
            $table->decimal('load15', 8, 2)->nullable();
            $table->unsignedInteger('swap_used_mb')->nullable();
            $table->unsignedInteger('swap_total_mb')->nullable();
            $table->unsignedBigInteger('disk_read_bytes')->nullable();
            $table->unsignedBigInteger('disk_write_bytes')->nullable();
            $table->unsignedInteger('processes')->nullable();
            $table->unsignedBigInteger('uptime_seconds')->nullable();
        });

        Schema::table('servers', function (Blueprint $table) {
            $table->string('os_name', 120)->nullable();
            $table->string('kernel', 120)->nullable();
            $table->unsignedSmallInteger('cpu_cores')->nullable();
            $table->json('disk_partitions')->nullable();
        });

        Schema::create('alert_rules', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->string('metric', 20);
            $table->decimal('threshold', 10, 2);
            $table->unsignedSmallInteger('duration_minutes')->default(5);
            $table->string('severity', 10);
            $table->boolean('enabled')->default(true);
            $table->timestamps();

            $table->index(['enabled', 'server_id']);
        });

        Schema::create('alerts', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->foreignId('alert_rule_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 20);
            $table->string('metric', 20)->nullable();
            $table->string('severity', 10);
            $table->string('status', 15);
            $table->string('title', 200);
            $table->string('message', 500)->nullable();
            $table->decimal('value', 12, 2)->nullable();
            $table->string('fingerprint', 100);
            $table->unsignedInteger('occurrences')->default(1);
            $table->timestamp('opened_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('acknowledged_at')->nullable();
            $table->foreignId('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_notified_at')->nullable();
            $table->timestamps();

            $table->index(['team_id', 'status', 'id']);
            $table->index(['fingerprint', 'status']);
            $table->index(['status', 'resolved_at']);
        });

        // Members already subscribed by email get alert notices too, as new members do.
        DB::table('notification_channels')->where('type', 'email')->orderBy('id')
            ->each(fn (object $channel) => DB::table('notification_subscriptions')->insertOrIgnore([
                'notification_channel_id' => $channel->id, 'event' => 'alert.triggered',
            ]));
    }

    public function down(): void
    {
        DB::table('notification_subscriptions')->whereIn('event', ['alert.triggered', 'alert.resolved'])->delete();
        Schema::dropIfExists('alerts');
        Schema::dropIfExists('alert_rules');

        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn(['os_name', 'kernel', 'cpu_cores', 'disk_partitions']);
        });

        Schema::table('server_metrics', function (Blueprint $table) {
            $table->dropColumn(['load5', 'load15', 'swap_used_mb', 'swap_total_mb', 'disk_read_bytes', 'disk_write_bytes', 'processes', 'uptime_seconds']);
        });
    }
};
