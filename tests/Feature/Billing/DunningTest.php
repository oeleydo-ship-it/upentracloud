<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Billing\Events\InvoicePaid;
use App\Domains\Billing\Events\PaymentFailed as PaymentFailedEvent;
use App\Domains\Billing\Gateways\FakeBillingGateway;
use App\Domains\Billing\Jobs\EnforceDunning;
use App\Domains\Billing\Notifications\PaymentFailed;
use App\Domains\Billing\Notifications\ServersDeletedForNonPayment;
use App\Domains\Billing\Notifications\ServersResumed;
use App\Domains\Domains\Drivers\FakeDns;
use App\Domains\Domains\Models\Domain;
use App\Domains\Notifications\Notifications\ServerSuspended;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Providers\Data\CreateServerData;
use App\Domains\Providers\Drivers\FakeProvider;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    Bus::fake();
    FakeSshService::install();
    $this->dns = FakeDns::install();
    Date::setTestNow('2026-11-01 09:00:00');
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->team = onBusinessPlan(Team::query()->findOrFail($this->owner->current_team_id));
    $this->billing = FakeBillingGateway::install();
    $this->billing->unpaid = true;
    $this->account = ProviderAccount::query()->create(['team_id' => null, 'type' => ProviderType::Fake, 'name' => 'Platform', 'credentials' => ['token' => 't']]);
});

function dunningServer(Team $team, ProviderAccount $account, ServerMode $mode = ServerMode::Managed): Server
{
    $remote = app(FakeProvider::class)->createServer(new CreateServerData('web', 'fake-1', 'small', ''));

    return Server::factory()->ready()->create([
        'team_id' => $team->id, 'mode' => $mode, 'provider_account_id' => $account->id, 'provider_server_id' => $remote->id,
    ]);
}

function runDunning(string $at): void
{
    Date::setTestNow($at);
    (new EnforceDunning)->handle();
}

it('starts a grace period and emails the owners once when a payment fails', function () {
    PaymentFailedEvent::dispatch($this->team->id);
    PaymentFailedEvent::dispatch($this->team->id); // Stripe retries

    $team = $this->team->fresh();
    expect($team->dunning_step)->toBe('grace')
        ->and($team->past_due_since?->toDateTimeString())->toBe('2026-11-01 09:00:00');
    Notification::assertSentToTimes($this->owner, PaymentFailed::class, 1);
});

it('suspends only the team managed servers after the grace period, emailing once', function () {
    $managed = dunningServer($this->team, $this->account);
    $own = dunningServer($this->team, $this->account, ServerMode::OwnProvider);
    $byo = Server::factory()->byo()->create(['team_id' => $this->team->id, 'status' => ServerStatus::Ready]);
    $otherTeam = onBusinessPlan(Team::factory()->create());
    $theirs = dunningServer($otherTeam, $this->account);
    PaymentFailedEvent::dispatch($this->team->id);

    runDunning('2026-11-07 09:00:00');
    expect($managed->fresh()->status)->toBe(ServerStatus::Ready);

    runDunning('2026-11-08 09:00:01');
    runDunning('2026-11-08 10:00:00');

    expect($managed->fresh()->status)->toBe(ServerStatus::Suspended)
        ->and($own->fresh()->status)->toBe(ServerStatus::Ready)
        ->and($byo->fresh()->status)->toBe(ServerStatus::Ready)
        ->and($theirs->fresh()->status)->toBe(ServerStatus::Ready)
        ->and($this->team->fresh()->dunning_step)->toBe('suspended')
        ->and(app(FakeProvider::class)->actions())->toContain("power_off:{$managed->provider_server_id}");
    Notification::assertSentToTimes($this->owner, ServerSuspended::class, 1);
});

it('deletes suspended servers and their apps after the further period, with their DNS', function () {
    $managed = dunningServer($this->team, $this->account);
    $app = Application::factory()->create(['server_id' => $managed->id, 'team_id' => $this->team->id]);
    Domain::query()->create(['team_id' => $this->team->id, 'application_id' => $app->id, 'hostname' => 'shop-x.upentra.test', 'kind' => 'platform', 'verified_at' => now()]);
    $this->dns->records['shop-x.upentra.test'] = '203.0.113.10';
    PaymentFailedEvent::dispatch($this->team->id);
    runDunning('2026-11-08 10:00:00');

    runDunning('2026-11-22 09:00:00');
    expect($managed->fresh()->status)->toBe(ServerStatus::Suspended);

    runDunning('2026-11-22 10:00:01');
    runDunning('2026-11-23 10:00:00');

    expect(Server::withoutTeamScope()->withTrashed()->find($managed->id)->status)->toBeIn([ServerStatus::Deleting, ServerStatus::Deleted])
        ->and(Application::withoutTeamScope()->find($app->id))->toBeNull()
        ->and($this->dns->records)->toBe([])
        ->and($this->team->fresh()->dunning_step)->toBe('deleted');
    Notification::assertSentToTimes($this->owner, ServersDeletedForNonPayment::class, 1);
});

it('stops during grace when the invoice is paid', function () {
    $managed = dunningServer($this->team, $this->account);
    PaymentFailedEvent::dispatch($this->team->id);

    $this->billing->unpaid = false;
    InvoicePaid::dispatch($this->team->id);
    runDunning('2026-11-20 10:00:00');

    expect($this->team->fresh()->dunning_step)->toBeNull()
        ->and($this->team->fresh()->past_due_since)->toBeNull()
        ->and($managed->fresh()->status)->toBe(ServerStatus::Ready);
    Notification::assertNotSentTo($this->owner, ServersResumed::class);
});

it('powers suspended servers back on when paid, emailing once even on replay', function () {
    $managed = dunningServer($this->team, $this->account);
    PaymentFailedEvent::dispatch($this->team->id);
    runDunning('2026-11-08 10:00:00');

    $this->billing->unpaid = false;
    InvoicePaid::dispatch($this->team->id);
    InvoicePaid::dispatch($this->team->id);

    expect($managed->fresh()->status)->toBe(ServerStatus::Ready)
        ->and($this->team->fresh()->dunning_step)->toBeNull()
        ->and(app(FakeProvider::class)->actions())->toContain("power_on:{$managed->provider_server_id}");
    Notification::assertSentToTimes($this->owner, ServersResumed::class, 1);
});

it('uses the durations the super admin set', function () {
    $admin = User::factory()->create();
    app(PlatformSettings::class)->set(PlatformSettingKey::BillingGraceDays, 2, $admin);
    app(PlatformSettings::class)->set(PlatformSettingKey::BillingDeleteAfterDays, 3, $admin);
    $managed = dunningServer($this->team, $this->account);
    PaymentFailedEvent::dispatch($this->team->id);

    runDunning('2026-11-03 09:00:01');
    expect($managed->fresh()->status)->toBe(ServerStatus::Suspended);

    runDunning('2026-11-06 09:00:02');
    expect($this->team->fresh()->dunning_step)->toBe('deleted');
});

it('ignores a payment failure that arrives after the invoice was paid', function () {
    $this->billing->unpaid = false; // Stripe says nothing is unpaid any more

    PaymentFailedEvent::dispatch($this->team->id);

    expect($this->team->fresh()->dunning_step)->toBeNull();
    Notification::assertNothingSent();
});

it('checks with Stripe before powering anything off, and stops if the bill was settled', function () {
    $managed = dunningServer($this->team, $this->account);
    PaymentFailedEvent::dispatch($this->team->id);
    $this->billing->unpaid = false; // paid, but the invoice.paid webhook never arrived

    runDunning('2026-11-08 10:00:00');

    expect($managed->fresh()->status)->toBe(ServerStatus::Ready)
        ->and($this->team->fresh()->dunning_step)->toBeNull();
});

it('keeps going when a different invoice is paid but another is still unpaid', function () {
    PaymentFailedEvent::dispatch($this->team->id);

    InvoicePaid::dispatch($this->team->id); // e.g. a threshold invoice; Stripe still reports an unpaid one

    expect($this->team->fresh()->dunning_step)->toBe('grace');
});

it('powers off managed servers created or still provisioning after suspension, and deletes them all at the end', function () {
    $first = dunningServer($this->team, $this->account);
    PaymentFailedEvent::dispatch($this->team->id);
    runDunning('2026-11-08 10:00:00');
    $later = dunningServer($this->team, $this->account); // slipped through, e.g. was provisioning
    $provisioning = dunningServer($this->team, $this->account);
    $provisioning->forceFill(['status' => ServerStatus::Provisioning])->save();

    runDunning('2026-11-09 10:00:00');
    expect($later->fresh()->status)->toBe(ServerStatus::Suspended);

    runDunning('2026-11-23 10:00:00');
    foreach ([$first, $later, $provisioning] as $server) {
        expect(Server::withoutTeamScope()->withTrashed()->find($server->id)->status)->toBeIn([ServerStatus::Deleting, ServerStatus::Deleted]);
    }
});

it('starts the same process when a subscription ends while managed servers still run, and stops on resubscribing', function () {
    $team = Team::factory()->create(['owner_id' => $this->owner->id]);
    $team->members()->syncWithoutDetaching([$this->owner->id => ['role' => 'owner']]);
    $managed = dunningServer($team, $this->account);
    $this->billing->unpaid = false;

    runDunning('2026-11-02 10:00:00');
    expect($team->fresh()->dunning_step)->toBe('grace')->and($team->fresh()->dunning_reason)->toBe('no_subscription');

    runDunning('2026-11-09 10:00:01');
    expect($managed->fresh()->status)->toBe(ServerStatus::Suspended);

    onPlan($team, 'price_business_test');
    runDunning('2026-11-10 10:00:00');
    expect($team->fresh()->dunning_step)->toBeNull()->and($managed->fresh()->status)->toBe(ServerStatus::Ready);
});
