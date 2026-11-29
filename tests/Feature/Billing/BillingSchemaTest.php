<?php

declare(strict_types=1);

use App\Domains\Billing\Contracts\BillingGateway;
use App\Domains\Billing\Gateways\FakeBillingGateway;
use App\Domains\Billing\Models\Plan;
use App\Domains\Billing\Models\UsageRecord;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Schema;
use Laravel\Cashier\Cashier;

it('seeds the four plans with the spec limits and no prices', function () {
    $this->seed(PlanSeeder::class);

    expect(Plan::query()->orderBy('sort')->get()->map(fn (Plan $p) => [
        $p->slug, $p->max_servers, $p->max_apps, $p->max_deploys_per_month, $p->max_members, $p->priority_support, $p->price_monthly, $p->stripe_price_id,
    ])->all())->toBe([
        ['free', 1, 2, 50, 1, false, null, null],
        ['starter', 3, 15, 500, 3, false, null, null],
        ['pro', 15, null, 5000, 10, false, null, null],
        ['business', null, null, null, null, true, null, null],
    ]);

    // Re-seeding keeps an admin's edits.
    Plan::query()->where('slug', 'pro')->update(['max_servers' => 20, 'stripe_price_id' => 'price_pro']);
    $this->seed(PlanSeeder::class);
    expect(Plan::query()->where('slug', 'pro')->value('max_servers'))->toBe(20)
        ->and(Plan::query()->count())->toBe(4);
});

it('bills the team, using the owner email', function () {
    $owner = User::factory()->withPersonalTeam()->create(['email' => 'owner@example.com']);
    $team = Team::query()->findOrFail($owner->current_team_id);

    expect(Cashier::$customerModel)->toBe(Team::class)
        ->and($team->stripeEmail())->toBe('owner@example.com')
        ->and($team->subscriptions()->getForeignKeyName())->toBe('team_id')
        ->and(Schema::hasColumns('teams', ['stripe_id', 'pm_type', 'pm_last_four', 'trial_ends_at', 'past_due_since', 'suspended_at', 'dunning_step']))->toBeTrue()
        ->and(Schema::hasColumns('subscription_items', ['meter_id', 'meter_event_name']))->toBeTrue();
});

it('stores customer prices next to provider costs on servers', function () {
    $server = Server::factory()->create();
    $server->forceFill(['hourly_price' => '0.01234', 'monthly_cap' => '9.00'])->save();

    expect($server->fresh()->hourly_price)->toBe('0.01234')->and($server->fresh()->monthly_cap)->toBe('9.00');
});

it('records each server hour once', function () {
    $server = Server::factory()->create();
    $row = ['team_id' => $server->team_id, 'server_id' => $server->id, 'kind' => 'managed_hour', 'period' => '2026-11', 'hour_at' => '2026-11-23 10:00:00', 'quantity' => 1, 'amount' => 822];
    UsageRecord::query()->create($row);

    expect(fn () => UsageRecord::query()->create($row))->toThrow(UniqueConstraintViolationException::class);
});

it('uses the fake billing gateway in tests', function () {
    expect(app(BillingGateway::class))->toBeInstanceOf(FakeBillingGateway::class);
});

it('seeds each plan with its quotas and feature switches', function () {
    $this->seed(PlanSeeder::class);

    expect(Plan::query()->orderBy('sort')->get()->map(fn (Plan $p) => [
        $p->slug, $p->max_databases, $p->max_domains, $p->max_backup_schedules, $p->max_backup_retention_days,
        $p->hourly_backups, $p->api_access, $p->max_api_tokens, $p->api_requests_per_minute, $p->ip_allowlist,
    ])->all())->toBe([
        ['free', 2, 2, 1, 7, false, false, 0, 60, false],
        ['starter', 10, 20, 5, 14, false, true, 3, 60, false],
        ['pro', 50, 100, 25, 30, true, true, 10, 120, true],
        ['business', null, null, null, 90, true, true, null, 300, true],
    ]);

    expect(Schema::hasTable('plan_limit_warnings'))->toBeTrue();
});
