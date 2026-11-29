<?php

declare(strict_types=1);

use App\Domains\Backups\Models\BackupDestination;
use App\Domains\Billing\Models\Plan;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\IpRestriction;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    Plan::query()->where('slug', 'starter')->update(['stripe_price_id' => 'price_starter']);
    Plan::query()->where('slug', 'pro')->update(['stripe_price_id' => 'price_pro']);
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->team = Team::query()->findOrFail($this->owner->current_team_id);
});

it('refuses new IP allowlist rules on a plan without them', function () {
    $this->actingAs($this->owner)->post("/teams/{$this->team->ulid}/ip-restrictions", ['ip_or_cidr' => '203.0.113.0/24'])
        ->assertSessionHasErrors(['plan' => 'IP allowlists are on the Pro plan and up. Upgrade to use them.']);

    onPlan($this->team, 'price_pro');
    $this->actingAs($this->owner)->post("/teams/{$this->team->ulid}/ip-restrictions", ['ip_or_cidr' => '203.0.113.0/24'])
        ->assertSessionHasNoErrors();
    expect(IpRestriction::withoutTeamScope()->where('team_id', $this->team->id)->count())->toBe(1);
});

it('still enforces and lets the team delete rules it has after a downgrade', function () {
    $rule = IpRestriction::withoutTeamScope()->create(['team_id' => $this->team->id, 'ip_or_cidr' => '203.0.113.0/24']);

    $this->actingAs($this->owner)->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
        ->get("/teams/{$this->team->ulid}/ip-restrictions")->assertForbidden();

    $this->actingAs($this->owner)->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
        ->delete("/teams/{$this->team->ulid}/ip-restrictions/{$rule->ulid}")->assertSessionHasNoErrors();
    expect(IpRestriction::withoutTeamScope()->count())->toBe(0);
});

it('tells the IP allowlist page whether the plan has it', function () {
    $this->actingAs($this->owner)->get("/teams/{$this->team->ulid}/ip-restrictions")
        ->assertInertia(fn ($page) => $page->where('available', false)->where('upgradeMessage', 'IP allowlists are on the Pro plan and up. Upgrade to use them.'));
});

function scheduleBackup(User $owner, Team $team, string $frequency, int $retention): TestResponse
{
    $server = Server::factory()->ready()->create(['team_id' => $team->id]);
    $destination = BackupDestination::withoutTeamScope()->create([
        'team_id' => $team->id, 'name' => 'S3', 'driver' => 's3', 'bucket' => 'b', 'region' => 'us-east-1', 'credentials' => ['key' => 'k', 'secret' => 's'],
    ]);

    return test()->actingAs($owner)->post('/backups/schedules', [
        'destination_ulid' => $destination->ulid, 'server_ulid' => $server->ulid, 'frequency' => $frequency, 'retention_days' => $retention,
    ]);
}

it('keeps backup schedules within the plan retention and frequency', function () {
    onPlan($this->team, 'price_starter'); // 14 days, no hourly

    scheduleBackup($this->owner, $this->team, 'daily', 30)
        ->assertSessionHasErrors(['retention_days' => 'Your Starter plan keeps backups up to 14 days. Upgrade to keep them longer.']);
    scheduleBackup($this->owner, $this->team, 'hourly', 7)
        ->assertSessionHasErrors(['frequency' => 'Hourly backups are on the Pro plan and up. Upgrade to use them.']);
    scheduleBackup($this->owner, $this->team, 'daily', 14)->assertSessionHasNoErrors();
});

it('allows hourly backups and longer retention on Pro', function () {
    onPlan($this->team, 'price_pro');

    scheduleBackup($this->owner, $this->team, 'hourly', 30)->assertSessionHasNoErrors();

    $this->actingAs($this->owner)->get('/backups')
        ->assertInertia(fn ($page) => $page->where('backupRules.maxRetentionDays', 30)->where('backupRules.hourly', true)->where('backupRules.quota.used', 1));
});
