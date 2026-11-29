<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\Billing\Models\Plan;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;

/**
 * The spec's four plans (§9.1; quotas and features from plan 2026-11-30). Prices and Stripe
 * price IDs are left for the super admin; existing plans are never changed, so re-seeding
 * keeps their edits.
 */
final class PlanSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [
            ['slug' => 'free', 'name' => 'Free', 'max_servers' => 1, 'max_apps' => 2, 'max_deploys_per_month' => 50, 'max_members' => 1,
                'max_databases' => 2, 'max_domains' => 2, 'max_backup_schedules' => 1, 'max_backup_retention_days' => 7, 'hourly_backups' => false,
                'api_access' => false, 'max_api_tokens' => 0, 'api_requests_per_minute' => 60, 'ip_allowlist' => false, 'priority_support' => false, 'sort' => 1],
            ['slug' => 'starter', 'name' => 'Starter', 'max_servers' => 3, 'max_apps' => 15, 'max_deploys_per_month' => 500, 'max_members' => 3,
                'max_databases' => 10, 'max_domains' => 20, 'max_backup_schedules' => 5, 'max_backup_retention_days' => 14, 'hourly_backups' => false,
                'api_access' => true, 'max_api_tokens' => 3, 'api_requests_per_minute' => 60, 'ip_allowlist' => false, 'priority_support' => false, 'sort' => 2],
            ['slug' => 'pro', 'name' => 'Pro', 'max_servers' => 15, 'max_apps' => null, 'max_deploys_per_month' => 5000, 'max_members' => 10,
                'max_databases' => 50, 'max_domains' => 100, 'max_backup_schedules' => 25, 'max_backup_retention_days' => 30, 'hourly_backups' => true,
                'api_access' => true, 'max_api_tokens' => 10, 'api_requests_per_minute' => 120, 'ip_allowlist' => true, 'priority_support' => false, 'sort' => 3],
            ['slug' => 'business', 'name' => 'Business', 'max_servers' => null, 'max_apps' => null, 'max_deploys_per_month' => null, 'max_members' => null,
                'max_databases' => null, 'max_domains' => null, 'max_backup_schedules' => null, 'max_backup_retention_days' => 90, 'hourly_backups' => true,
                'api_access' => true, 'max_api_tokens' => null, 'api_requests_per_minute' => 300, 'ip_allowlist' => true, 'priority_support' => true, 'sort' => 4],
        ];

        // The 2026_11_23 seed_plans migration runs this before later columns exist; the
        // 2026_11_30 migration then backfills those columns for the seeded slugs.
        $columns = array_flip(Schema::getColumnListing('plans'));

        foreach ($plans as $plan) {
            Plan::query()->firstOrCreate(['slug' => $plan['slug']], array_intersect_key($plan, $columns));
        }
    }
}
