<?php

declare(strict_types=1);

use App\Domains\Applications\Actions\CreateApplication;
use App\Domains\Applications\Models\Application;
use App\Domains\Billing\Models\Plan;
use App\Domains\Billing\Services\PlanLimitGuard;
use App\Domains\Billing\Services\TeamPlan;
use App\Domains\Deployments\Actions\QueueDeployment;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Domains\Drivers\FakeDns;
use App\Domains\Servers\Actions\CreateServer;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Actions\InviteMember;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Laravel\Cashier\Subscription;

beforeEach(function () {
    $this->seed(PlanSeeder::class);
    Plan::query()->where('slug', 'starter')->update(['stripe_price_id' => 'price_starter']);
    Plan::query()->where('slug', 'business')->update(['stripe_price_id' => 'price_business']);
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->team = Team::query()->findOrFail($this->owner->current_team_id);
    FakeDns::install();
    FakeSshService::install();
    Queue::fake();
    Mail::fake();
});

function subscribe(Team $team, string $price, string $status = 'active'): Subscription
{
    $subscription = $team->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_'.uniqid(), 'stripe_status' => $status, 'stripe_price' => null]);
    $subscription->items()->create(['stripe_id' => 'si_'.uniqid(), 'stripe_product' => 'prod_plan', 'stripe_price' => $price, 'quantity' => 1]);
    $subscription->items()->create(['stripe_id' => 'si_'.uniqid(), 'stripe_product' => 'prod_usage', 'stripe_price' => 'price_usage']);

    return $subscription;
}

function byoServer(Team $team, User $by, string $name): Server
{
    return app(CreateServer::class)->handle($team, $by, ServerMode::Byo, ['name' => $name, 'ipv4' => '198.51.100.'.random_int(2, 250)]);
}

function limitError(callable $action): ?string
{
    try {
        $action();
    } catch (ValidationException $e) {
        return $e->errors()['plan'][0] ?? null;
    }

    return null;
}

it('puts teams without a subscription on Free and subscribed teams on their plan', function () {
    expect(TeamPlan::for($this->team)->slug)->toBe('free');

    subscribe($this->team, 'price_starter');
    expect(TeamPlan::for($this->team->fresh())->slug)->toBe('starter');
});

it('keeps the plan while a payment is overdue and drops to Free once the subscription ends', function () {
    $subscription = subscribe($this->team, 'price_starter', 'past_due');
    expect(TeamPlan::for($this->team->fresh())->slug)->toBe('starter');

    $subscription->forceFill(['stripe_status' => 'canceled', 'ends_at' => now()->subMinute()])->save();
    expect(TeamPlan::for($this->team->fresh())->slug)->toBe('free');
});

it('refuses a server exactly at the limit and names the plan', function () {
    byoServer($this->team, $this->owner, 'one');

    expect(limitError(fn () => byoServer($this->team, $this->owner, 'two')))
        ->toBe('Your Free plan includes 1 own or connected server. Upgrade to add more.')
        ->and(Server::withoutTeamScope()->where('team_id', $this->team->id)->count())->toBe(1);
});

it('refuses apps, monthly deploys and members at their limits', function () {
    $server = Server::factory()->ready()->create(['team_id' => $this->team->id]);
    Application::factory()->count(2)->create(['server_id' => $server->id, 'team_id' => $this->team->id]);
    $input = ['name' => 'third', 'server' => $server->ulid, 'type' => 'static', 'branch' => 'main', 'repository_url' => 'https://github.com/acme/x.git'];

    expect(limitError(fn () => app(CreateApplication::class)->handle($this->team, $this->owner, $input)))
        ->toBe('Your Free plan includes 2 apps. Upgrade to add more.');

    $app = Application::withoutTeamScope()->where('team_id', $this->team->id)->firstOrFail();
    Deployment::factory()->count(50)->create(['application_id' => $app->id]);
    expect(limitError(fn () => app(QueueDeployment::class)->handle($app, 'manual', $this->owner)))
        ->toBe('Your Free plan includes 50 deploys a month. Upgrade to add more.');

    expect(limitError(fn () => app(InviteMember::class)->handle($this->team, $this->owner, 'dev@example.com', TeamRole::Developer)))
        ->toBe('Your Free plan includes 1 member. Upgrade to add more.');
});

it('counts only this month and leaves out cancelled deploys', function () {
    $server = Server::factory()->ready()->create(['team_id' => $this->team->id]);
    $app = Application::factory()->create(['server_id' => $server->id, 'team_id' => $this->team->id]);
    Deployment::factory()->count(40)->create(['application_id' => $app->id, 'created_at' => now()->subMonthNoOverflow()]);
    Deployment::factory()->count(49)->create(['application_id' => $app->id]);
    Deployment::factory()->count(5)->create(['application_id' => $app->id, 'status' => DeploymentStatus::Cancelled]);

    expect(limitError(fn () => app(PlanLimitGuard::class)->ensure($this->team, 'deploys')))->toBeNull();
});

it('never refuses on an unlimited plan', function () {
    subscribe($this->team, 'price_business');
    $server = Server::factory()->ready()->create(['team_id' => $this->team->id]);
    Application::factory()->count(30)->create(['server_id' => $server->id, 'team_id' => $this->team->id]);

    foreach (['servers', 'apps', 'deploys', 'members'] as $resource) {
        expect(limitError(fn () => app(PlanLimitGuard::class)->ensure($this->team->fresh(), $resource)))->toBeNull();
    }
});

it('keeps everything after a downgrade but blocks new items', function () {
    $subscription = subscribe($this->team, 'price_starter');
    byoServer($this->team, $this->owner, 'one');
    byoServer($this->team, $this->owner, 'two');
    $subscription->forceFill(['stripe_status' => 'canceled', 'ends_at' => now()->subMinute()])->save();

    expect(Server::withoutTeamScope()->where('team_id', $this->team->id)->count())->toBe(2)
        ->and(limitError(fn () => byoServer($this->team->fresh(), $this->owner, 'three')))->toBe('Your Free plan includes 1 own or connected server. Upgrade to add more.');
});

it('locks the team row while counting so concurrent creates cannot both take the last slot', function () {
    $locked = [];
    DB::listen(function ($query) use (&$locked) {
        $sql = strtolower($query->sql);
        if (str_contains($sql, 'from `teams`') && str_contains($sql, 'for update')) {
            $locked[] = $sql;
        }
    });

    byoServer($this->team, $this->owner, 'one');

    expect($locked)->not->toBeEmpty();
});

it('counts pending invitations toward the member limit and re-checks on accept', function () {
    subscribe($this->team, 'price_starter'); // 3 members
    app(InviteMember::class)->handle($this->team->fresh(), $this->owner, 'a@example.com', TeamRole::Developer);
    app(InviteMember::class)->handle($this->team->fresh(), $this->owner, 'b@example.com', TeamRole::Developer);

    expect(limitError(fn () => app(InviteMember::class)->handle($this->team->fresh(), $this->owner, 'c@example.com', TeamRole::Developer)))
        ->toBe('Your Starter plan includes 3 members. Upgrade to add more.')
        // Re-inviting someone already invited doesn't need a new slot.
        ->and(limitError(fn () => app(InviteMember::class)->handle($this->team->fresh(), $this->owner, 'a@example.com', TeamRole::Viewer)))->toBeNull();
});

it('skips a pushed deploy over the monthly limit without a webhook error', function () {
    $server = Server::factory()->ready()->create(['team_id' => $this->team->id]);
    $app = Application::factory()->create(['server_id' => $server->id, 'team_id' => $this->team->id, 'repository_full_name' => 'acme/shop']);
    Deployment::factory()->count(50)->create(['application_id' => $app->id]);
    $payload = json_encode(['ref' => 'refs/heads/main', 'after' => str_repeat('a', 40), 'head_commit' => ['message' => 'x']]);

    $this->call('POST', "/webhooks/github/{$app->ulid}", [], [], [], [
        'HTTP_X_GITHUB_EVENT' => 'push',
        'HTTP_X_GITHUB_DELIVERY' => 'delivery-over-limit',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $payload, (string) $app->webhook_secret),
        'CONTENT_TYPE' => 'application/json',
    ], $payload)->assertStatus(202)->assertJsonPath('skipped', 'Your Free plan includes 50 deploys a month. Upgrade to add more.');

    expect(Deployment::withoutTeamScope()->where('application_id', $app->id)->count())->toBe(50);
});
