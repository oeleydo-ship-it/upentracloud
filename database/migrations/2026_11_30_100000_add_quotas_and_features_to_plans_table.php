<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * More plan quotas (null = unlimited) and feature switches, plus the dedupe table for the
 * 80% warning emails. The four seeded plans get the agreed defaults; an admin edits them later.
 */
return new class extends Migration
{
    /** @var array<string, array<string, int|bool|null>> */
    private const DEFAULTS = [
        'free' => ['max_databases' => 2, 'max_domains' => 2, 'max_backup_schedules' => 1, 'max_backup_retention_days' => 7, 'hourly_backups' => false, 'api_access' => false, 'max_api_tokens' => 0, 'api_requests_per_minute' => 60, 'ip_allowlist' => false],
        'starter' => ['max_databases' => 10, 'max_domains' => 20, 'max_backup_schedules' => 5, 'max_backup_retention_days' => 14, 'hourly_backups' => false, 'api_access' => true, 'max_api_tokens' => 3, 'api_requests_per_minute' => 60, 'ip_allowlist' => false],
        'pro' => ['max_databases' => 50, 'max_domains' => 100, 'max_backup_schedules' => 25, 'max_backup_retention_days' => 30, 'hourly_backups' => true, 'api_access' => true, 'max_api_tokens' => 10, 'api_requests_per_minute' => 120, 'ip_allowlist' => true],
        'business' => ['max_databases' => null, 'max_domains' => null, 'max_backup_schedules' => null, 'max_backup_retention_days' => 90, 'hourly_backups' => true, 'api_access' => true, 'max_api_tokens' => null, 'api_requests_per_minute' => 300, 'ip_allowlist' => true],
    ];

    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->unsignedInteger('max_databases')->nullable()->after('max_members');
            $table->unsignedInteger('max_domains')->nullable()->after('max_databases');
            $table->unsignedInteger('max_backup_schedules')->nullable()->after('max_domains');
            $table->unsignedSmallInteger('max_backup_retention_days')->nullable()->after('max_backup_schedules');
            $table->boolean('hourly_backups')->default(false)->after('max_backup_retention_days');
            $table->boolean('api_access')->default(false)->after('hourly_backups');
            $table->unsignedInteger('max_api_tokens')->nullable()->after('api_access');
            $table->unsignedInteger('api_requests_per_minute')->default(60)->after('max_api_tokens');
            $table->boolean('ip_allowlist')->default(false)->after('api_requests_per_minute');
        });

        foreach (self::DEFAULTS as $slug => $values) {
            DB::table('plans')->where('slug', $slug)->update($values);
        }

        Schema::create('plan_limit_warnings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('resource', 30);
            $table->char('period', 7);
            $table->timestamps();

            $table->unique(['team_id', 'resource', 'period']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_limit_warnings');

        Schema::table('plans', function (Blueprint $table) {
            $table->dropColumn([
                'max_databases', 'max_domains', 'max_backup_schedules', 'max_backup_retention_days',
                'hourly_backups', 'api_access', 'max_api_tokens', 'api_requests_per_minute', 'ip_allowlist',
            ]);
        });
    }
};
