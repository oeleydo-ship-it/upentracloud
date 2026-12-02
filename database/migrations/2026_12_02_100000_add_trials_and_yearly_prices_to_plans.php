<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Free trials and yearly billing. Each plan gets its trial length (0 = none) and a yearly
 * price beside the monthly one; earlier Stripe prices remember which billing period they had.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->unsignedSmallInteger('trial_days')->default(0)->after('priority_support');
            $table->decimal('price_yearly', 10, 2)->nullable()->after('stripe_price_id');
            $table->string('yearly_stripe_price_id', 100)->nullable()->after('price_yearly');
        });

        Schema::table('plan_prices', function (Blueprint $table) {
            $table->string('interval', 5)->default('month')->after('stripe_price_id');
        });
    }

    public function down(): void
    {
        Schema::table('plan_prices', function (Blueprint $table) {
            $table->dropColumn('interval');
        });

        Schema::table('plans', function (Blueprint $table) {
            $table->dropColumn(['trial_days', 'price_yearly', 'yearly_stripe_price_id']);
        });
    }
};
