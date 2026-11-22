<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('source_control_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 20);
            $table->string('provider_user_id', 50);
            $table->string('username', 100);
            $table->text('token');
            $table->string('scopes', 255)->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'provider']);
        });

        Schema::create('applications', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->string('name', 50);
            $table->string('slug', 60);
            $table->string('type', 20);
            $table->string('detected_type', 20)->nullable();
            $table->string('repository_url', 500);
            $table->string('repository_provider', 20);
            $table->string('repository_full_name', 200)->nullable();
            $table->string('branch', 200);
            $table->boolean('auto_deploy')->default(true);
            $table->text('webhook_secret');
            $table->text('deploy_key_public');
            $table->text('deploy_key_private');
            $table->unsignedBigInteger('github_deploy_key_id')->nullable();
            $table->unsignedBigInteger('github_hook_id')->nullable();
            $table->unsignedSmallInteger('port_blue')->nullable();
            $table->unsignedSmallInteger('port_green')->nullable();
            $table->string('active_color', 5)->nullable();
            $table->string('web_directory', 100)->nullable();
            $table->string('health_check_path', 200)->default('/');
            $table->text('deploy_script')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index('team_id');
        });

        // One live slug per server; deleted apps free their slug (NULL never collides).
        Schema::table('applications', function (Blueprint $table) {
            $table->string('live_slug', 60)->nullable()->storedAs('IF(deleted_at IS NULL, slug, NULL)');
            $table->unique(['server_id', 'live_slug']);
        });

        Schema::create('environments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->string('name', 30);
            $table->timestamps();

            $table->unique(['application_id', 'name']);
        });

        Schema::create('environment_variables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('environment_id')->constrained()->cascadeOnDelete();
            $table->string('key', 128);
            $table->text('value');
            $table->timestamps();

            $table->unique(['environment_id', 'key']);
        });

        Schema::create('deployments', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20);
            $table->string('trigger', 20);
            $table->string('commit_sha', 64)->nullable();
            $table->string('commit_message', 500)->nullable();
            $table->string('branch', 200);
            $table->foreignId('triggered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('rollback_of')->nullable()->constrained('deployments')->nullOnDelete();
            $table->string('release_path', 300)->nullable();
            $table->string('color', 5)->nullable();
            $table->text('failure_reason')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['application_id', 'id']);
            $table->index(['application_id', 'status']);
        });

        Schema::create('deployment_stages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('deployment_id')->constrained()->cascadeOnDelete();
            $table->string('stage', 20);
            $table->string('status', 20);
            $table->longText('output');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();

            $table->unique(['deployment_id', 'stage']);
        });

        Schema::create('containers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->foreignId('deployment_id')->nullable()->constrained()->nullOnDelete();
            $table->string('container_id', 80);
            $table->string('name', 200);
            $table->string('image', 300)->nullable();
            $table->string('color', 5)->nullable();
            $table->timestamps();
        });

        Schema::create('domains', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->string('hostname', 253)->unique();
            $table->string('kind', 10);
            $table->timestamp('verified_at')->nullable();
            $table->string('certificate_status', 10)->default('none');
            $table->timestamp('certificate_expires_at')->nullable();
            $table->text('failure_reason')->nullable();
            $table->timestamps();

            $table->index(['application_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('domains');
        Schema::dropIfExists('containers');
        Schema::dropIfExists('deployment_stages');
        Schema::dropIfExists('deployments');
        Schema::dropIfExists('environment_variables');
        Schema::dropIfExists('environments');
        Schema::dropIfExists('applications');
        Schema::dropIfExists('source_control_accounts');
    }
};
