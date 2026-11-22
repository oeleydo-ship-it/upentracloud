<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('templates', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('slug', 60)->unique();
            $table->string('icon', 300)->nullable();
            $table->string('category', 20);
            $table->string('description', 300);
            $table->longText('docker_template');
            $table->json('environment_variables');
            $table->unsignedSmallInteger('web_port');
            $table->unsignedInteger('min_ram_mb');
            $table->string('version', 40);
            $table->string('ready_path', 200)->default('/');
            $table->unsignedSmallInteger('ready_timeout')->default(180);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'category']);
        });

        Schema::create('template_installs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('application_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('template_id')->constrained()->restrictOnDelete();
            $table->string('template_version', 40);
            $table->timestamps();

            $table->index('team_id');
        });

        Schema::table('applications', function (Blueprint $table) {
            $table->string('source', 10)->default('git')->after('type');
            $table->string('repository_url', 500)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->dropColumn('source');
        });
        Schema::dropIfExists('template_installs');
        Schema::dropIfExists('templates');
    }
};
