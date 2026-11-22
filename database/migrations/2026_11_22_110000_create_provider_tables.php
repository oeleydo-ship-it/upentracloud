<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_accounts', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            // null = a platform account (managed servers), owned by super admins.
            $table->foreignId('team_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('type', 30);
            $table->string('name', 80);
            $table->text('credentials');
            $table->timestamp('last_validated_at')->nullable();
            $table->timestamps();

            $table->index(['team_id', 'type']);
        });

        Schema::create('provider_regions', function (Blueprint $table) {
            $table->id();
            $table->string('provider_type', 30);
            $table->string('slug', 50);
            $table->string('name', 100);
            $table->boolean('available')->default(true);
            $table->timestamps();

            $table->unique(['provider_type', 'slug']);
        });

        Schema::create('provider_sizes', function (Blueprint $table) {
            $table->id();
            $table->string('provider_type', 30);
            $table->string('slug', 50);
            $table->string('name', 100);
            $table->unsignedSmallInteger('cpus');
            $table->unsignedInteger('memory_mb');
            $table->unsignedInteger('disk_gb');
            $table->decimal('price_hourly', 10, 5);
            $table->decimal('price_monthly', 10, 2);
            $table->char('currency', 3);
            $table->json('regions');
            $table->boolean('available')->default(true);
            $table->timestamps();

            $table->unique(['provider_type', 'slug']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_sizes');
        Schema::dropIfExists('provider_regions');
        Schema::dropIfExists('provider_accounts');
    }
};
