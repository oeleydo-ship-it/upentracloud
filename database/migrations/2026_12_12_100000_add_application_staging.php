<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->foreignId('staging_for_id')->nullable()->unique()->constrained('applications')->nullOnDelete();
        });
        Schema::table('deployments', function (Blueprint $table): void {
            $table->longText('template_release')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('deployments', fn (Blueprint $table) => $table->dropColumn('template_release'));
        Schema::table('applications', function (Blueprint $table): void {
            $table->dropForeign(['staging_for_id']);
            $table->dropUnique(['staging_for_id']);
            $table->dropColumn('staging_for_id');
        });
    }
};
