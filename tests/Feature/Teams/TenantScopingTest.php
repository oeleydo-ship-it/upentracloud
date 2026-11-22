<?php

declare(strict_types=1);

use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Widget;

beforeEach(function () {
    Route::middleware(['web', 'auth'])->group(function () {
        Route::get('/test/widgets', fn () => Widget::query()->pluck('name'));
        Route::get('/test/widgets/{widget}', fn (Widget $widget) => $widget->name);
    });
});

function widgetFor(User $user, string $name): Widget
{
    return app(CurrentTeam::class)->bypass(
        fn () => Widget::create(['team_id' => $user->current_team_id, 'name' => $name]),
    );
}

it('only lists the current team rows', function () {
    $alice = User::factory()->withPersonalTeam()->create();
    $bob = User::factory()->withPersonalTeam()->create();
    widgetFor($alice, 'alice-widget');
    widgetFor($bob, 'bob-widget');

    $this->actingAs($alice)->get('/test/widgets')->assertExactJson(['alice-widget']);
});

it("returns 404 for another team's ulid", function () {
    $alice = User::factory()->withPersonalTeam()->create();
    $bob = User::factory()->withPersonalTeam()->create();
    $bobWidget = widgetFor($bob, 'b');

    $this->actingAs($alice)->get("/test/widgets/{$bobWidget->ulid}")->assertNotFound();
});

it('fills team_id from the current team on create', function () {
    $alice = User::factory()->withPersonalTeam()->create();
    app(CurrentTeam::class)->set($alice->currentTeam);

    expect(Widget::create(['name' => 'x'])->team_id)->toBe($alice->current_team_id);
});

it('falls back to the personal team when the current team is not theirs', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $other = Team::factory()->create();
    $user->forceFill(['current_team_id' => $other->id])->save();

    $this->actingAs($user)->get('/dashboard')->assertOk();

    expect($user->fresh()->current_team_id)->toBe($user->personalTeam()->id);
});

it('creates a personal team for a user who has none', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/dashboard')->assertOk();

    expect($user->fresh()->currentTeam?->personal_team)->toBeTrue();
});

it('switches to a team the user belongs to', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $team = Team::factory()->for($user, 'owner')->create();

    $this->actingAs($user)->put('/current-team', ['team' => $team->ulid])->assertRedirect();

    expect($user->fresh()->current_team_id)->toBe($team->id);
});

it('refuses to switch to a team the user is not in', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $other = Team::factory()->create();

    $this->actingAs($user)->put('/current-team', ['team' => $other->ulid])->assertForbidden();

    expect($user->fresh()->current_team_id)->toBe($user->personalTeam()->id);
});

it('shares the current team and team list with every page', function () {
    $user = User::factory()->withPersonalTeam()->create();
    Team::factory()->for($user, 'owner')->create(['name' => 'Acme']);

    $this->actingAs($user)->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('currentTeam.name', $user->personalTeam()->name)
        ->where('currentTeam.role', 'owner')
        ->where('currentTeam.ulid', $user->personalTeam()->ulid)
        ->has('teams', 2)
        ->where('teams.1.name', 'Acme'));
});

it('returns no tenant rows when no team is set (fails closed)', function () {
    $alice = User::factory()->withPersonalTeam()->create();
    widgetFor($alice, 'alice-widget');
    app(CurrentTeam::class)->set(null);

    expect(Widget::query()->count())->toBe(0)
        ->and(app(CurrentTeam::class)->bypass(fn () => Widget::query()->count()))->toBe(1)
        ->and(Widget::withoutTeamScope()->count())->toBe(1);
});

it('scopes API requests authenticated with a token to the user\'s current team', function () {
    Route::middleware(['api', 'auth:sanctum'])->get('/api/test/widgets', fn () => Widget::query()->pluck('name'));
    $alice = User::factory()->withPersonalTeam()->create();
    $bob = User::factory()->withPersonalTeam()->create();
    widgetFor($alice, 'alice-widget');
    widgetFor($bob, 'bob-widget');

    Sanctum::actingAs($alice, ['read']);

    $this->getJson('/api/test/widgets')->assertExactJson(['alice-widget']);
});
