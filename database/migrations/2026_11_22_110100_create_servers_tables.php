<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('servers', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('provider_account_id')->nullable()->constrained()->nullOnDelete();
            $table->string('mode', 20);
            $table->string('provider_type', 30)->nullable();
            $table->string('provider_server_id', 64)->nullable();
            $table->string('name', 63);
            $table->string('region', 50)->nullable();
            $table->string('size', 50)->nullable();
            $table->string('status', 20);
            $table->string('ipv4', 45)->nullable();
            $table->string('ipv6', 45)->nullable();
            $table->unsignedSmallInteger('ssh_port')->default(22);
            $table->string('host_key_fingerprint', 100)->nullable();
            $table->char('agent_token_hash', 64)->nullable();
            $table->char('byo_token_hash', 64)->nullable()->unique();
            $table->timestamp('byo_token_expires_at')->nullable();
            $table->string('failed_step', 50)->nullable();
            $table->text('failure_reason')->nullable();
            $table->decimal('hourly_cost', 10, 5)->nullable();
            $table->decimal('monthly_cost', 10, 2)->nullable();
            $table->timestamp('provisioned_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['team_id', 'status']);
            $table->unique(['provider_type', 'provider_server_id']);
        });

        Schema::create('ssh_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->unique()->constrained()->cascadeOnDelete();
            $table->text('public_key');
            $table->text('private_key');
            $table->string('fingerprint', 100);
            $table->timestamps();
        });

        Schema::create('server_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->string('message', 500)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['server_id', 'id']);
        });

        Schema::create('server_tasks', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 100);
            $table->string('status', 20);
            $table->integer('exit_code')->nullable();
            $table->longText('output');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['server_id', 'id']);
        });

        Schema::create('server_metrics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->timestamp('recorded_at');
            $table->decimal('cpu_percent', 5, 2);
            $table->decimal('load1', 8, 2);
            $table->unsignedInteger('memory_used_mb');
            $table->unsignedInteger('memory_total_mb');
            $table->decimal('disk_used_gb', 10, 2);
            $table->decimal('disk_total_gb', 10, 2);
            $table->unsignedBigInteger('net_rx_bytes');
            $table->unsignedBigInteger('net_tx_bytes');

            $table->index(['server_id', 'recorded_at']);
            $table->index('recorded_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_metrics');
        Schema::dropIfExists('server_tasks');
        Schema::dropIfExists('server_events');
        Schema::dropIfExists('ssh_keys');
        Schema::dropIfExists('servers');
    }
};
