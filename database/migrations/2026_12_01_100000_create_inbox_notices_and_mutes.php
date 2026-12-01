<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** In-app notices per member, per-server mutes, and the backup.failed event for existing members. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbox_notices', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('event', 40);
            $table->string('severity', 10);
            $table->string('title', 200);
            $table->string('body', 500)->nullable();
            $table->string('url', 500)->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'team_id', 'read_at', 'id']);
            $table->index('created_at');
        });

        Schema::create('notification_mutes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['user_id', 'server_id']);
        });

        DB::table('notification_channels')->where('type', 'email')->orderBy('id')
            ->each(fn (object $channel) => DB::table('notification_subscriptions')->insertOrIgnore([
                'notification_channel_id' => $channel->id, 'event' => 'backup.failed',
            ]));
    }

    public function down(): void
    {
        DB::table('notification_subscriptions')->where('event', 'backup.failed')->delete();
        Schema::dropIfExists('notification_mutes');
        Schema::dropIfExists('inbox_notices');
    }
};
