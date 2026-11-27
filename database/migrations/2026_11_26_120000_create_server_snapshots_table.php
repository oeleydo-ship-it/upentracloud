<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('server_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('status', 32)->default('completed');
            $table->timestamps();
            $table->index(['team_id', 'server_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_snapshots');
    }
};
