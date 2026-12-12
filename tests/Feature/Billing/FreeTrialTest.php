<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Models\AuditLog;
use App\Domains\Billing\Gateways\FakeBillingGateway;
use App\Domains\Billing\Models\Plan;
use App\Domains\Billing\Notifications\TrialEnded;
use App\Domains\Billing\Notifications\TrialEndingSoon;
use App\Domains\Billing\Services\PlanLimitGuard;
use App\Domains\Billing\Services\TeamPlan;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->billing = FakeBillingGateway::install();
    config(['billing.metered_price_id' => 'price_usage', 'cashier.webhook.secret' => 'whsec_test']);
    $this->pro = Plan::query()->where('slug', 'pro')->firstOrFail();
    $this->pro->forceFill(['stripe_price_id' => 'price_pro', 'price_monthly' => '29.00', 'trial_days' => 14, 'trial_requires_card' => false])->save();
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->team = Team::query()->findOrFail($this->owner->current_team_id);
    $this->team->forceFill(['stripe_id' => 'cus_known'])->save();
});

function startTrial(User $user, Team $team, string $plan = 'pro')
{
    return test()->actingAs($user)->post("/teams/{$team->ulid}/billing/trial", ['plan' => $plan]);
}

describe('admin settings', function () {
    beforeEach(fn () => $this->admin = User::factory()->withPersonalTeam()->superAdmin()->create());

    it('sets whether a plan trial needs a card, or follows the platform default', function () {
        foreach ([true, false, null] as $value) {
            $this->actingAs($this->admin)->put("/admin/plans/{$this->pro->ulid}", [
                'name' => 'Pro', 'stripe_price_id' => 'price_pro', 'is_active' => true, 'trial_days' => 7, 'trial_requires_card' => $value,
            ])->assertSessionHasNoErrors();

            expect($this->pro->fresh()->trial_requires_card)->toBe($value);
        }

        expect(AuditLog::query()->where('action', 'billing.plan_edited')->get()->pluck('changes')->filter(fn ($c) => array_key_exists('trial_requires_card', (array) $c)))->not->toBeEmpty();
    });

    it('keeps the card setting when a request leaves it out, and refuses non-booleans', function () {
        $this->actingAs($this->admin)->put("/admin/plans/{$this->pro->ulid}", ['name' => 'Pro', 'stripe_price_id' => 'price_pro', 'is_active' => true])
            ->assertSessionHasNoErrors();
        expect($this->pro->fresh()->trial_requires_card)->toBeFalse();

        $this->actingAs($this->admin)->put("/admin/plans/{$this->pro->ulid}", ['name' => 'Pro', 'is_active' => true, 'trial_requires_card' => 'maybe'])
            ->assertSessionHasErrors('trial_requires_card');
    });

    it('sets the platform default for card-required trials, audit-logged', function () {
        $this->actingAs($this->admin)->put('/admin/plans/trial-settings', ['trial_requires_card' => false])->assertSessionHasNoErrors();

        expect(app(PlatformSettings::class)->get(PlatformSettingKey::BillingTrialRequiresCard))->toBeFalse()
            ->and(AuditLog::query()->where('action', 'platform.setting_changed')->latest('id')->first()->changes)
            ->toHaveKey(PlatformSettingKey::BillingTrialRequiresCard->value);

        $this->actingAs($this->admin)->put('/admin/plans/trial-settings', ['trial_requires_card' => 'x'])->assertSessionHasErrors('trial_requires_card');
    });

    it('requires a card by default, and a plan follows the default unless it overrides it', function () {
        expect(app(PlatformSettings::class)->get(PlatformSettingKey::BillingTrialRequiresCard))->toBeTrue();

        $this->pro->forceFill(['trial_requires_card' => null])->save();
        expect($this->pro->fresh()->trialRequiresCard())->toBeTrue();

        app(PlatformSettings::class)->set(PlatformSettingKey::BillingTrialRequiresCard, false, $this->admin);
        expect($this->pro->fresh()->trialRequiresCard())->toBeFalse();
    });

    it('shows the card setting on the plans page', function () {
        $this->actingAs($this->admin)->get('/admin/plans')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('plans.2.slug', 'pro')
            ->where('plans.2.trialRequiresCard', false)
            ->where('plans.2.trialRequiresCardEffective', false)
            ->where('trialSettings.requiresCard', true));
    });

    it('lets only super admins change trial settings', function () {
        $this->actingAs($this->owner)->put('/admin/plans/trial-settings', ['trial_requires_card' => false])->assertForbidden();
    });
});

describe('trial without a card', function () {
    it('starts at once, without Stripe, and gives the plan quotas and features', function () {
        startTrial($this->owner, $this->team)->assertRedirect()->assertSessionHasNoErrors();

        $team = $this->team->fresh();
        expect($this->billing->checkouts)->toBe([])
            ->and($team->trial_plan_id)->toBe($this->pro->id)
            ->and($team->trial_ends_at->isSameDay(now()->addDays(14)))->toBeTrue()
            ->and($team->trial_used_at)->not->toBeNull()
            ->and($this->owner->fresh()->trial_used_at)->not->toBeNull()
            ->and(TeamPlan::for($team)->slug)->toBe('pro')
            ->and(TeamPlan::interval($team))->toBe(Plan::TRIAL)
            ->and(app(PlanLimitGuard::class)->features($team)['apiAccess'])->toBe((bool) $this->pro->api_access)
            ->and(AuditLog::query()->where('action', 'billing.trial_started')->sole()->changes)->toMatchArray(['plan' => 'pro', 'days' => 14, 'card' => false]);
    });

    it('is refused when the plan trial needs a card', function () {
        $this->pro->forceFill(['trial_requires_card' => true])->save();

        startTrial($this->owner, $this->team)->assertSessionHasErrors('plan');
        expect($this->team->fresh()->trial_plan_id)->toBeNull();
    });

    it('is refused for plans without a trial, Free, and inactive plans', function () {
        $this->pro->forceFill(['trial_days' => 0])->save();
        startTrial($this->owner, $this->team)->assertSessionHasErrors('plan');
        startTrial($this->owner, $this->team, 'free')->assertSessionHasErrors('plan');

        $this->pro->forceFill(['trial_days' => 14, 'is_active' => false])->save();
        startTrial($this->owner, $this->team)->assertSessionHasErrors('plan');

        expect($this->team->fresh()->trial_plan_id)->toBeNull();
    });

    it('lets only owners start a trial', function () {
        foreach ([TeamRole::Admin, TeamRole::Developer, TeamRole::Viewer] as $role) {
            startTrial(trialMember($this->team, $role), $this->team)->assertForbidden();
        }
    });

    it('gives a team one trial only', function () {
        startTrial($this->owner, $this->team)->assertSessionHasNoErrors();
        $this->travel(15)->days();
        $this->artisan('billing:trials')->assertSuccessful();

        startTrial($this->owner, $this->team->fresh())->assertSessionHasErrors(['plan' => 'This team has already used its free trial.']);
    });

    it('gives no trial to a team that had a subscription or owns a plan for life', function () {
        onPlan($this->team, 'price_pro', 'canceled');
        $this->team->subscriptions()->update(['ends_at' => now()->subDay()]);
        startTrial($this->owner, $this->team)->assertSessionHasErrors('plan');

        $other = User::factory()->withPersonalTeam()->create();
        $team = Team::query()->findOrFail($other->current_team_id);
        $team->forceFill(['lifetime_plan_id' => $this->pro->id, 'lifetime_purchased_at' => now()])->save();
        startTrial($other, $team)->assertSessionHasErrors('plan');
    });

    it('gives a user one trial across the teams they own', function () {
        startTrial($this->owner, $this->team)->assertSessionHasNoErrors();

        $second = Team::factory()->create(['owner_id' => $this->owner->id]);

        startTrial($this->owner, $second)->assertSessionHasErrors(['plan' => "You've already used a free trial on another team."]);
    });

    it('refuses a trial to a team already on a subscription', function () {
        onPlan($this->team, 'price_pro');

        startTrial($this->owner, $this->team)->assertSessionHasErrors('plan');
    });

    it('takes the rest of the trial into Stripe Checkout when a card is added', function () {
        startTrial($this->owner, $this->team);
        $this->travel(4)->days();

        $this->actingAs($this->owner)->post("/teams/{$this->team->ulid}/billing/checkout", ['plan' => 'pro'])->assertRedirect('https://checkout.stripe.test/pro');

        expect($this->billing->checkouts)->toBe([['team' => $this->team->id, 'plan' => 'pro', 'trialDays' => 10]]);
    });

    it('gives no Checkout trial after the trial has run out', function () {
        startTrial($this->owner, $this->team);
        $this->travel(15)->days();
        $this->artisan('billing:trials');

        $this->actingAs($this->owner)->post("/teams/{$this->team->ulid}/billing/checkout", ['plan' => 'pro']);

        expect($this->billing->checkouts)->toBe([['team' => $this->team->id, 'plan' => 'pro']]);
    });

    it('ends the local trial once a subscription arrives from Stripe', function () {
        startTrial($this->owner, $this->team);

        trialWebhook(['id' => 'evt_1', 'type' => 'customer.subscription.created', 'data' => ['object' => [
            'id' => 'sub_new', 'customer' => 'cus_known', 'status' => 'trialing', 'metadata' => ['type' => 'default'], 'billing_thresholds' => null,
            'trial_end' => now()->addDays(14)->getTimestamp(),
            'items' => ['data' => [['id' => 'si_1', 'price' => ['id' => 'price_pro', 'product' => 'prod_pro'], 'quantity' => 1]]],
        ]]])->assertOk();

        $team = $this->team->fresh();
        expect($team->trial_plan_id)->toBeNull()
            ->and(TeamPlan::for($team)->slug)->toBe('pro')
            ->and(TeamPlan::interval($team))->toBe(Plan::MONTH);
    });
});

describe('trial with a card', function () {
    beforeEach(fn () => $this->pro->forceFill(['trial_requires_card' => true])->save());

    it('starts through Stripe Checkout with the plan trial days', function () {
        $this->actingAs($this->owner)->post("/teams/{$this->team->ulid}/billing/checkout", ['plan' => 'pro'])->assertRedirect('https://checkout.stripe.test/pro');

        expect($this->billing->checkouts)->toBe([['team' => $this->team->id, 'plan' => 'pro', 'trialDays' => 14]]);
    });

    it('marks the team and its owner as having used their trial once Stripe reports it', function () {
        trialWebhook(['id' => 'evt_2', 'type' => 'customer.subscription.created', 'data' => ['object' => [
            'id' => 'sub_t', 'customer' => 'cus_known', 'status' => 'trialing', 'metadata' => ['type' => 'default'], 'billing_thresholds' => null,
            'trial_end' => now()->addDays(14)->getTimestamp(),
            'items' => ['data' => [['id' => 'si_1', 'price' => ['id' => 'price_pro', 'product' => 'prod_pro'], 'quantity' => 1]]],
        ]]])->assertOk();

        expect($this->team->fresh()->trial_used_at)->not->toBeNull()
            ->and($this->owner->fresh()->trial_used_at)->not->toBeNull();
    });

    it('gives no Checkout trial to an owner who used one on another team', function () {
        $this->owner->forceFill(['trial_used_at' => now()->subMonth()])->save();

        $this->actingAs($this->owner)->post("/teams/{$this->team->ulid}/billing/checkout", ['plan' => 'pro']);

        expect($this->billing->checkouts)->toBe([['team' => $this->team->id, 'plan' => 'pro']]);
    });

    it('emails owners when Stripe says the trial ends soon, once', function () {
        Notification::fake();
        $payload = ['id' => 'evt_3', 'type' => 'customer.subscription.trial_will_end', 'data' => ['object' => [
            'id' => 'sub_t', 'customer' => 'cus_known', 'status' => 'trialing', 'trial_end' => now()->addDays(3)->getTimestamp(),
            'items' => ['data' => [['id' => 'si_1', 'price' => ['id' => 'price_pro', 'product' => 'prod_pro'], 'quantity' => 1]]],
        ]]];

        trialWebhook($payload)->assertOk();
        trialWebhook(['id' => 'evt_4'] + $payload)->assertOk();

        Notification::assertSentToTimes($this->owner, TrialEndingSoon::class, 1);
        Notification::assertSentTo($this->owner, TrialEndingSoon::class, fn (TrialEndingSoon $n) => $n->cardOnFile && $n->planName === 'Pro');
    });

    it('emails owners when a card trial is cancelled before it converts', function () {
        Notification::fake();
        $subscription = onPlan($this->team, 'price_pro', 'trialing')->subscription('default');
        $end = now()->addDays(2)->getTimestamp();

        trialWebhook(['id' => 'evt_5', 'type' => 'customer.subscription.deleted', 'data' => ['object' => [
            'id' => $subscription->stripe_id, 'customer' => 'cus_known', 'status' => 'canceled', 'trial_end' => $end, 'ended_at' => $end,
            'items' => ['data' => [['id' => 'si_1', 'price' => ['id' => 'price_pro', 'product' => 'prod_pro'], 'quantity' => 1]]],
        ]]])->assertOk();

        Notification::assertSentTo($this->owner, TrialEnded::class);
        expect($this->team->fresh()->trial_ended_at)->not->toBeNull();
    });
});

describe('expiry of trials without a card', function () {
    beforeEach(function () {
        Notification::fake();
        startTrial($this->owner, $this->team);
    });

    it('reminds owners a few days before the end, once', function () {
        $this->travel(10)->days();
        $this->artisan('billing:trials')->assertSuccessful();
        Notification::assertNothingSent();

        $this->travel(1)->days();
        $this->artisan('billing:trials')->assertSuccessful();
        $this->artisan('billing:trials')->assertSuccessful();

        Notification::assertSentToTimes($this->owner, TrialEndingSoon::class, 1);
        Notification::assertSentTo($this->owner, TrialEndingSoon::class, fn (TrialEndingSoon $n) => ! $n->cardOnFile && $n->planName === 'Pro');
    });

    it('moves the team to Free at the end, keeping its servers and apps', function () {
        $app = Application::factory()->create(['server_id' => Server::factory()->ready()->create(['team_id' => $this->team->id])->id]);

        $this->travel(15)->days();
        $this->artisan('billing:trials')->assertSuccessful();
        $this->artisan('billing:trials')->assertSuccessful();

        $team = $this->team->fresh();
        expect(TeamPlan::for($team)->slug)->toBe('free')
            ->and($team->trial_plan_id)->toBeNull()
            ->and($team->trial_ended_at)->not->toBeNull()
            ->and(Application::withoutTeamScope()->find($app->id))->not->toBeNull()
            ->and(AuditLog::query()->where('action', 'billing.trial_ended')->count())->toBe(1);
        Notification::assertSentToTimes($this->owner, TrialEnded::class, 1);
    });

    it('treats the plan as Free as soon as the end passes, before the job runs', function () {
        $this->travel(15)->days();

        expect(TeamPlan::for($this->team->fresh())->slug)->toBe('free');
    });

    it('leaves a team that subscribed in the meantime alone', function () {
        onPlan($this->team, 'price_pro', 'trialing');
        $this->travel(15)->days();
        $this->artisan('billing:trials')->assertSuccessful();

        Notification::assertNotSentTo($this->owner, TrialEnded::class);
        expect(TeamPlan::for($this->team->fresh())->slug)->toBe('pro');
    });

    it('is scheduled', function () {
        $events = collect(app(Schedule::class)->events())->map(fn ($e) => (string) $e->command);

        expect($events->contains(fn (string $c) => str_contains($c, 'billing:trials')))->toBeTrue();
    });
});

describe('billing page', function () {
    it('offers a trial without a card, and how long it is', function () {
        $this->actingAs($this->owner)->get("/teams/{$this->team->ulid}/billing")->assertInertia(fn (AssertableInertia $page) => $page
            ->where('plans.2.slug', 'pro')
            ->where('plans.2.trialOffered', true)
            ->where('plans.2.trialRequiresCard', false)
            ->where('trial', null));
    });

    it('shows a running trial, days left and its end, also to the banner', function () {
        startTrial($this->owner, $this->team);
        $this->travel(4)->days();

        $this->actingAs($this->owner->fresh())->get("/teams/{$this->team->ulid}/billing")->assertInertia(fn (AssertableInertia $page) => $page
            ->where('plan.slug', 'pro')
            ->where('subscribed', false)
            ->where('trial.kind', 'no_card')
            ->where('trial.plan', 'Pro')
            ->where('trial.daysLeft', 10)
            ->where('trial.endsAt', fn (string $at) => str_starts_with($at, now()->addDays(10)->format('Y-m-d')))
            ->where('trialBanner.daysLeft', 10)
            ->where('plans.2.trialOffered', false));
    });

    it('shows a card trial on the banner too', function () {
        onPlan($this->team, 'price_pro', 'trialing');
        $this->team->subscription('default')->forceFill(['trial_ends_at' => now()->addDays(5)])->save();

        $this->actingAs($this->owner)->get("/teams/{$this->team->ulid}/billing")->assertInertia(fn (AssertableInertia $page) => $page
            ->where('trial.kind', 'card')
            ->where('trial.daysLeft', 5)
            ->where('trialBanner.kind', 'card'));
    });
});

function trialMember(Team $team, TeamRole $role): User
{
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => $role->value]);
    $user->forceFill(['current_team_id' => $team->id])->save();

    return $user;
}

/** Posts a webhook signed the way Stripe signs them. */
function trialWebhook(array $payload)
{
    $body = json_encode($payload);
    $time = time();
    $signature = "t={$time},v1=".hash_hmac('sha256', "{$time}.{$body}", 'whsec_test');

    return test()->call('POST', '/webhooks/stripe', [], [], [], ['HTTP_STRIPE_SIGNATURE' => $signature, 'CONTENT_TYPE' => 'application/json'], $body);
}
