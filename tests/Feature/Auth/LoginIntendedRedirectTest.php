<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Teams\Models\Team;
use App\Models\User;

/*
 * After signing in, the user lands on the "intended" URL the auth middleware remembered when it
 * turned a signed-out request away. A background request (an Inertia link prefetch on hover, a
 * partial-reload poll, a fetch) is not somewhere the user meant to go, and its URL may point at
 * a record that no longer exists: signing in then followed it into a 404, which Inertia shows
 * as a "404 Not Found" popup over the login page instead of opening the dashboard.
 */

function signedInTeamOwner(): User
{
    $owner = User::query()->whereKey(Application::factory()->create()->team->owner_id)->sole();
    $owner->forceFill(['current_team_id' => Team::query()->where('owner_id', $owner->id)->value('id')])->save();

    return $owner;
}

$inertia = fn (array $extra = []) => [
    'X-Inertia' => 'true',
    'X-Requested-With' => 'XMLHttpRequest',
    'Accept' => 'text/html, application/xhtml+xml',
    ...$extra,
];

it('does not remember an Inertia prefetch as the page to open after sign-in', function () use ($inertia) {
    $this->get('/apps/01JZZZZZZZZZZZZZZZZZZZZZZZ', $inertia(['Purpose' => 'prefetch']))
        ->assertRedirect('/login');

    expect(session('url.intended'))->toBeNull();
});

it('does not remember a partial-reload poll as the page to open after sign-in', function () use ($inertia) {
    $this->get('/apps/01JZZZZZZZZZZZZZZZZZZZZZZZ', $inertia([
        'X-Inertia-Partial-Component' => 'apps/show',
        'X-Inertia-Partial-Data' => 'app',
    ]))->assertRedirect('/login');

    expect(session('url.intended'))->toBeNull();
});

it('does not remember a background fetch as the page to open after sign-in', function () {
    $this->get('/apps/01JZZZZZZZZZZZZZZZZZZZZZZZ', ['X-Requested-With' => 'XMLHttpRequest'])
        ->assertRedirect('/login');

    expect(session('url.intended'))->toBeNull();
});

it('still returns to the page a signed-out visitor opened', function () use ($inertia) {
    $this->get('/servers')->assertRedirect('/login');
    expect(session('url.intended'))->toEndWith('/servers');

    $this->get('/apps', $inertia())->assertRedirect('/login');
    expect(session('url.intended'))->toEndWith('/apps');
});

it('opens the dashboard after sign-in when a prefetch hit a missing page while signed out', function () use ($inertia) {
    $user = signedInTeamOwner();

    $this->get('/apps/01JZZZZZZZZZZZZZZZZZZZZZZZ', $inertia(['Purpose' => 'prefetch']));

    $this->post('/login', ['email' => $user->email, 'password' => 'password'], $inertia())
        ->assertRedirect('/dashboard');
});

it('opens the dashboard instead of a 404 when the remembered page has gone since', function () use ($inertia) {
    $user = signedInTeamOwner();
    session()->put('url.intended', url('/apps/01JZZZZZZZZZZZZZZZZZZZZZZZ'));

    $this->post('/login', ['email' => $user->email, 'password' => 'password'], $inertia())
        ->assertRedirect('/apps/01JZZZZZZZZZZZZZZZZZZZZZZZ');

    $this->get('/apps/01JZZZZZZZZZZZZZZZZZZZZZZZ', $inertia())
        ->assertRedirect('/dashboard');
});

it('still shows a 404 for a missing page outside the sign-in redirect', function () use ($inertia) {
    $this->actingAs(signedInTeamOwner())
        ->get('/apps/01JZZZZZZZZZZZZZZZZZZZZZZZ', $inertia())
        ->assertNotFound();
});
