<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lifetime plans: each plan can be sold once, for a one-time Stripe price, beside its
 * monthly and yearly prices. The team keeps the plan it bought for good.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->decimal('price_lifetime', 10, 2)->nullable()->after('yearly_stripe_price_id');
            $table->string('lifetime_stripe_price_id', 100)->nullable()->after('price_lifetime');
        });

        Schema::table('teams', function (Blueprint $table) {
            $table->foreignId('lifetime_plan_id')->nullable()->constrained('plans')->nullOnDelete();
            $table->timestamp('lifetime_purchased_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('teams', function (Blueprint $table) {
            $table->dropConstrainedForeignId('lifetime_plan_id');
            $table->dropColumn('lifetime_purchased_at');
        });

        Schema::table('plans', function (Blueprint $table) {
            $table->dropColumn(['price_lifetime', 'lifetime_stripe_price_id']);
        });
    }
};
