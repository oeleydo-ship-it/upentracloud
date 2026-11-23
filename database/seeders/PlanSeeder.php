<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\Billing\Models\Plan;
use Illuminate\Database\Seeder;

/**
 * The spec's four plans (§9.1). Prices and Stripe price IDs are left for the super admin;
 * existing plans are never changed, so re-seeding keeps their edits.
 */
final class PlanSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [
            ['slug' => 'free', 'name' => 'Free', 'max_servers' => 1, 'max_apps' => 2, 'max_deploys_per_month' => 50, 'max_members' => 1, 'priority_support' => false, 'sort' => 1],
            ['slug' => 'starter', 'name' => 'Starter', 'max_servers' => 3, 'max_apps' => 15, 'max_deploys_per_month' => 500, 'max_members' => 3, 'priority_support' => false, 'sort' => 2],
            ['slug' => 'pro', 'name' => 'Pro', 'max_servers' => 15, 'max_apps' => null, 'max_deploys_per_month' => 5000, 'max_members' => 10, 'priority_support' => false, 'sort' => 3],
            ['slug' => 'business', 'name' => 'Business', 'max_servers' => null, 'max_apps' => null, 'max_deploys_per_month' => null, 'max_members' => null, 'priority_support' => true, 'sort' => 4],
        ];

        foreach ($plans as $plan) {
            Plan::query()->firstOrCreate(['slug' => $plan['slug']], $plan);
        }
    }
}
