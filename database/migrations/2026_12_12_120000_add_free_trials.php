<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Free trials with or without a card. A trial without a card runs locally: the team's plan is
 * `trial_plan_id` until Cashier's generic `trial_ends_at`. `trial_used_at` on the team and on
 * the user who owned it limits each to one trial, whichever kind.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table): void {
            // null: the platform default (billing.trial_requires_card).
            $table->boolean('trial_requires_card')->nullable()->after('trial_days');
        });

        Schema::table('teams', function (Blueprint $table): void {
            $table->foreignId('trial_plan_id')->nullable()->after('trial_ends_at')->constrained('plans')->nullOnDelete();
            $table->timestamp('trial_used_at')->nullable()->after('trial_plan_id');
            $table->timestamp('trial_reminded_at')->nullable()->after('trial_used_at');
            $table->timestamp('trial_ended_at')->nullable()->after('trial_reminded_at');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('trial_used_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('trial_used_at'));

        Schema::table('teams', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('trial_plan_id');
            $table->dropColumn(['trial_used_at', 'trial_reminded_at', 'trial_ended_at']);
        });

        Schema::table('plans', fn (Blueprint $table) => $table->dropColumn('trial_requires_card'));
    }
};
