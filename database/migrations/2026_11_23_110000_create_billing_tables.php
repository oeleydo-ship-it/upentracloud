<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Billing (spec §9). The team is the Stripe customer, so Cashier's tables hang off teams
 * (its stock migrations assume users and aren't used).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teams', function (Blueprint $table) {
            $table->string('stripe_id')->nullable()->index();
            $table->string('pm_type')->nullable();
            $table->string('pm_last_four', 4)->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('past_due_since')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->string('dunning_step', 12)->nullable();
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('type');
            $table->string('stripe_id')->unique();
            $table->string('stripe_status');
            $table->string('stripe_price')->nullable();
            $table->integer('quantity')->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamps();

            $table->index(['team_id', 'stripe_status']);
        });

        Schema::create('subscription_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_id')->constrained()->cascadeOnDelete();
            $table->string('stripe_id')->unique();
            $table->string('stripe_product');
            $table->string('stripe_price');
            $table->string('meter_id')->nullable();
            $table->integer('quantity')->nullable();
            $table->string('meter_event_name')->nullable();
            $table->timestamps();

            $table->index(['subscription_id', 'stripe_price']);
        });

        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->string('slug', 30)->unique();
            $table->string('name', 50);
            $table->unsignedInteger('max_servers')->nullable();
            $table->unsignedInteger('max_apps')->nullable();
            $table->unsignedInteger('max_deploys_per_month')->nullable();
            $table->unsignedInteger('max_members')->nullable();
            $table->boolean('priority_support')->default(false);
            $table->decimal('price_monthly', 10, 2)->nullable();
            $table->string('stripe_price_id', 100)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('markup_rules', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->string('scope', 20);
            $table->string('provider_type', 30)->nullable();
            $table->string('size_slug', 100)->nullable();
            $table->string('type', 10);
            $table->decimal('value', 10, 2);
            $table->timestamps();

            $table->unique(['scope', 'provider_type', 'size_slug']);
        });

        Schema::create('usage_records', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 20);
            $table->char('period', 7);
            $table->dateTime('hour_at')->nullable();
            $table->unsignedBigInteger('quantity');
            // Managed usage in units of $0.00001 (the precision of servers.hourly_price), so
            // hours are charged exactly; the Stripe metered price is 0.001 cents per unit.
            $table->unsignedBigInteger('amount')->default(0);
            $table->timestamp('reported_at')->nullable();
            $table->timestamps();

            $table->unique(['server_id', 'kind', 'hour_at']);
            $table->index(['team_id', 'period', 'kind']);
            $table->index(['kind', 'reported_at']);
        });

        Schema::table('servers', function (Blueprint $table) {
            $table->decimal('hourly_price', 10, 5)->nullable();
            $table->decimal('monthly_cap', 10, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn(['hourly_price', 'monthly_cap']);
        });
        Schema::dropIfExists('usage_records');
        Schema::dropIfExists('markup_rules');
        Schema::dropIfExists('plans');
        Schema::dropIfExists('subscription_items');
        Schema::dropIfExists('subscriptions');
        Schema::table('teams', function (Blueprint $table) {
            $table->dropIndex(['stripe_id']);
            $table->dropColumn(['stripe_id', 'pm_type', 'pm_last_four', 'trial_ends_at', 'past_due_since', 'suspended_at', 'dunning_step']);
        });
    }
};
