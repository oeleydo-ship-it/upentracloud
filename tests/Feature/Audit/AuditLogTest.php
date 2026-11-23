<?php

declare(strict_types=1);

use App\Domains\Audit\Models\AuditLog;
use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

it('records team.member_role_changed with before and after', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    $team = Team::factory()->for($owner, 'owner')->create();
    $dev = User::factory()->withPersonalTeam()->create();
    $team->members()->attach($dev->id, ['role' => TeamRole::Developer->value]);

    $this->actingAs($owner)->put("/teams/{$team->ulid}/members/{$dev->ulid}", ['role' => 'admin']);

    $log = AuditLog::query()->where('action', 'team.member_role_changed')->sole();
    expect($log->team_id)->toBe($team->id)
        ->and($log->user_id)->toBe($owner->id)
        ->and($log->subject_type)->toBe($dev->getMorphClass())
        ->and($log->subject_id)->toBe($dev->id)
        ->and($log->changes)->toBe(['role' => ['developer', 'admin']])
        ->and($log->ip)->toBe('127.0.0.1');
});

it('records team creation, invitations and removals', function () {
    Mail::fake();
    $owner = User::factory()->withPersonalTeam()->create();

    $this->actingAs($owner)->post('/teams', ['name' => 'Acme']);
    $team = onBusinessPlan(Team::query()->where('name', 'Acme')->sole());
    $this->actingAs($owner)->post("/teams/{$team->ulid}/invitations", ['email' => 'x@example.com', 'role' => 'viewer']);
    $viewer = User::factory()->withPersonalTeam()->create();
    $team->members()->attach($viewer->id, ['role' => TeamRole::Viewer->value]);
    $this->actingAs($owner)->delete("/teams/{$team->ulid}/members/{$viewer->ulid}");

    expect(AuditLog::query()->where('team_id', $team->id)->orderBy('id')->pluck('action')->all())
        ->toBe(['team.created', 'team.member_invited', 'team.member_removed']);
});

it('redacts secret-looking keys', function () {
    app(AuditLogger::class)->record('x.test', null, [
        'api_key' => 'abc',
        'password' => 'p',
        'client_secret' => 's',
        'token' => 't',
        'name' => 'n',
    ]);

    // MySQL normalises JSON key order, so compare without order.
    expect(AuditLog::query()->latest('id')->firstOrFail()->changes)->toEqual([
        'api_key' => '[redacted]',
        'password' => '[redacted]',
        'client_secret' => '[redacted]',
        'token' => '[redacted]',
        'name' => 'n',
    ]);
});

it('defaults the team to the current team', function () {
    $user = User::factory()->withPersonalTeam()->create();
    app(CurrentTeam::class)->set($user->currentTeam);

    $log = app(AuditLogger::class)->record('x.test');

    expect($log->team_id)->toBe($user->current_team_id);
});
