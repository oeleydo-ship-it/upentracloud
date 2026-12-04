<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Domains\Drivers\FakeDns;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;

/*
 * "Deploy now" on an app that has never deployed, for a team out of monthly deploys:
 * the refusal comes back under `plan`, which the app page has to show (it used to
 * show nothing, so the button looked dead).
 */

beforeEach(function () {
    confirmedIdentity();
    FakeDns::install();
    FakeSshService::install();
    Queue::fake();
    $this->seed(PlanSeeder::class);
});

function ownerOfDeployApp(Application $app): User
{
    $owner = User::query()->whereKey(Team::query()->whereKey($app->team_id)->value('owner_id'))->sole();
    $owner->forceFill(['current_team_id' => $app->team_id])->save();

    return $owner;
}

it('refuses Deploy now under the plan key when the monthly deploys are used up', function () {
    $app = Application::factory()->create();
    $other = Application::factory()->create(['team_id' => $app->team_id, 'server_id' => $app->server_id]);
    Deployment::factory()->count(50)->create(['application_id' => $other->id, 'team_id' => $app->team_id]);
    $owner = ownerOfDeployApp($app);

    $this->actingAs($owner)
        ->from("/apps/{$app->ulid}")
        ->post("/apps/{$app->ulid}/deployments")
        ->assertRedirect("/apps/{$app->ulid}")
        ->assertSessionHasErrors(['plan' => 'Your Free plan includes 50 deploys a month. Upgrade to add more.']);

    expect(Deployment::withoutTeamScope()->where('application_id', $app->id)->count())->toBe(0);
});

it('tells the app page the deploy quota so it can explain why Deploy now is refused', function () {
    $app = Application::factory()->create();
    $other = Application::factory()->create(['team_id' => $app->team_id, 'server_id' => $app->server_id]);
    Deployment::factory()->count(50)->create(['application_id' => $other->id, 'team_id' => $app->team_id]);

    $this->actingAs(ownerOfDeployApp($app))->get("/apps/{$app->ulid}")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('apps/show')
            ->where('deployQuota.reached', true)
            ->where('deployQuota.used', 50)
            ->where('deployQuota.limit', 50)
            ->where('deployQuota.message', 'Your Free plan includes 50 deploys a month. Upgrade to add more.'));
});

it('leaves the deploy quota out for someone who cannot deploy', function () {
    $app = Application::factory()->create();
    $viewer = User::factory()->create();
    Team::query()->whereKey($app->team_id)->sole()->members()->attach($viewer, ['role' => 'viewer']);
    $viewer->forceFill(['current_team_id' => $app->team_id])->save();

    $this->actingAs($viewer)->get("/apps/{$app->ulid}")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('apps/show')
            ->where('can.deploy', false)
            ->where('deployQuota', null));
});
