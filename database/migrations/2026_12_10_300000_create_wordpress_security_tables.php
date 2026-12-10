<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WordPress Security (docs/superpowers/specs/2026-12-10-wordpress-security-design.md).
 * Tenant tables carry team_id + application_id; the advisory tables are global data
 * synced from the Wordfence Intelligence feed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wp_vulnerabilities', function (Blueprint $table) {
            $table->uuid('uuid')->primary();
            $table->string('title', 500);
            $table->text('description')->nullable();
            $table->string('cve', 40)->nullable()->index();
            $table->string('cve_link', 255)->nullable();
            $table->decimal('cvss_score', 3, 1)->nullable();
            $table->string('cvss_rating', 10)->nullable();
            $table->string('cvss_vector', 120)->nullable();
            $table->json('references')->nullable();
            $table->boolean('informational')->default(false);
            $table->json('copyright')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('source_updated_at')->nullable();
            $table->timestamp('synced_at')->nullable()->index();
        });

        Schema::create('wp_vulnerability_software', function (Blueprint $table) {
            $table->id();
            $table->uuid('vulnerability_uuid');
            $table->string('type', 10);
            $table->string('slug', 191);
            $table->string('name', 255)->nullable();
            $table->json('affected_versions');
            $table->json('patched_versions')->nullable();
            $table->string('remediation', 500)->nullable();

            $table->foreign('vulnerability_uuid')->references('uuid')->on('wp_vulnerabilities')->cascadeOnDelete();
            $table->index(['type', 'slug']);
        });

        Schema::create('wp_security_states', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('application_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('wp_version', 40)->nullable();
            $table->json('core_update')->nullable();
            $table->json('plugins')->nullable();
            $table->json('themes')->nullable();
            $table->timestamp('inventory_at')->nullable();
            $table->json('readiness')->nullable();
            $table->unsignedTinyInteger('score')->nullable();
            $table->json('score_breakdown')->nullable();
            $table->unsignedBigInteger('last_scan_id')->nullable();
            $table->timestamp('scanned_at')->nullable();
            $table->timestamps();
        });

        Schema::create('wp_security_scans', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 20);
            $table->string('trigger', 20);
            $table->string('status', 15);
            $table->unsignedTinyInteger('progress')->default(0);
            $table->string('stage', 40)->nullable();
            $table->boolean('cancel_requested')->default(false);
            $table->json('summary')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['application_id', 'id']);
            $table->index(['status', 'created_at']);
        });

        Schema::create('wp_security_findings', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->uuid('vulnerability_uuid');
            $table->string('component_type', 10);
            $table->string('component_slug', 191);
            $table->string('component_name', 255)->nullable();
            $table->string('installed_version', 40)->nullable();
            $table->string('fixed_version', 40)->nullable();
            $table->string('severity', 10);
            $table->string('status', 10);
            $table->string('ignore_reason', 500)->nullable();
            $table->foreignId('ignored_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('ignored_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->unsignedBigInteger('first_scan_id')->nullable();
            $table->timestamp('first_detected_at');
            $table->timestamp('last_seen_at');
            $table->timestamps();

            $table->unique(['application_id', 'vulnerability_uuid', 'component_type', 'component_slug'], 'wp_findings_unique');
            $table->index(['application_id', 'status', 'severity']);
            $table->index(['status', 'resolved_at']);
        });

        Schema::create('wp_security_actions', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 30);
            $table->string('target', 191)->nullable();
            $table->string('status', 15);
            $table->string('message', 500)->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['application_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wp_security_actions');
        Schema::dropIfExists('wp_security_findings');
        Schema::dropIfExists('wp_security_scans');
        Schema::dropIfExists('wp_security_states');
        Schema::dropIfExists('wp_vulnerability_software');
        Schema::dropIfExists('wp_vulnerabilities');
    }
};
