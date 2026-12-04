<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** One nightly smoke test of one marketplace template: install, check the sign-in page, remove. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('template_smoke_runs', function (Blueprint $table) {
            $table->id();
            $table->uuid('batch')->index();
            $table->foreignId('template_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('application_id')->nullable();
            $table->string('status', 16);
            $table->text('message')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->index(['template_id', 'finished_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('template_smoke_runs');
    }
};
