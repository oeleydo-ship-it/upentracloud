<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Managed servers are sold as fixed monthly plans, one per provider size, each billed as its
 * own Stripe subscription (one per server). Servers created before this stay billed by the
 * hour until they're deleted; they have no managed plan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('managed_server_plans', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->string('name', 50);
            $table->string('provider_type', 30);
            $table->string('size_slug', 100);
            $table->decimal('price_monthly', 10, 2);
            $table->string('stripe_price_id', 100)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();

            $table->unique(['provider_type', 'size_slug']);
        });

        Schema::table('servers', function (Blueprint $table) {
            $table->foreignId('managed_plan_id')->nullable()->after('monthly_cap')->constrained('managed_server_plans')->restrictOnDelete();
            // Set while a monthly managed server waits for its first payment; nothing is created at the provider until then.
            $table->timestamp('payment_pending_at')->nullable()->after('managed_plan_id');
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('managed_plan_id');
            $table->dropColumn('payment_pending_at');
        });

        Schema::dropIfExists('managed_server_plans');
    }
};
