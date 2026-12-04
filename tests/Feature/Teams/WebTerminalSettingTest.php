<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Models\AuditLog;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\TerminalSession;
use App\Domains\Servers\Terminal\TerminalMailbox;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->team = Team::query()->findOrFail($this->owner->current_team_id);
    $this->server = Server::factory()->ready()->create(['team_id' => $this->team->id]);
    confirmedIdentity();
});

function openTerminalSession(Server $server, User $user, string $status = 'open'): TerminalSession
{
    $session = new TerminalSession;
    $session->forceFill([
        'team_id' => $server->team_id, 'server_id' => $server->id, 'user_id' => $user->id,
        'status' => $status, 'cols' => 80, 'rows' => 24,
    ])->save();

    return $session;
}

it('is on for new teams', function () {
    expect($this->team->fresh()->web_terminal_enabled)->toBeTrue();
});

it('lets an owner turn the web terminal off', function () {
    $this->actingAs($this->owner)->put("/teams/{$this->team->ulid}/web-terminal", ['enabled' => false])->assertRedirect();

    expect($this->team->fresh()->web_terminal_enabled)->toBeFalse()
        ->and(AuditLog::query()->where('action', 'team.web_terminal_disabled')->exists())->toBeTrue();
});

it("refuses members who can't manage the team", function () {
    $member = serverMember($this->server, TeamRole::Developer);

    $this->actingAs($member)->put("/teams/{$this->team->ulid}/web-terminal", ['enabled' => false])->assertForbidden();

    expect($this->team->fresh()->web_terminal_enabled)->toBeTrue();
});

it("blocks terminals and consoles while it's off", function () {
    $this->team->forceFill(['web_terminal_enabled' => false])->save();
    $app = Application::factory()->create(['team_id' => $this->team->id, 'server_id' => $this->server->id]);
    $this->actingAs($this->owner);

    $this->postJson("/servers/{$this->server->ulid}/terminal-sessions", ['cols' => 80, 'rows' => 24])
        ->assertForbidden()
        ->assertExactJson(['error' => 'The web terminal is turned off for this team. An owner or admin can turn it on in Team settings.']);
    $this->postJson("/servers/{$this->server->ulid}/console", ['command' => 'uptime'])->assertForbidden();
    $this->postJson("/servers/{$this->server->ulid}/tools/terminal", ['command' => 'uptime'])->assertForbidden();
    $this->postJson("/apps/{$app->ulid}/console", ['command' => 'php -v'])->assertForbidden();

    expect(TerminalSession::withoutTeamScope()->exists())->toBeFalse();
});

it('ends open terminals when turned off', function () {
    $session = openTerminalSession($this->server, $this->owner);
    $mailbox = app(TerminalMailbox::class);

    $this->actingAs($this->owner)->put("/teams/{$this->team->ulid}/web-terminal", ['enabled' => false]);

    expect($mailbox->drain($session->ulid))->toBe([['t' => 'x']]);
    $this->postJson("/terminal-sessions/{$session->ulid}/input", ['t' => 'h'])->assertForbidden();
});

it("leaves other teams' terminals alone", function () {
    $other = User::factory()->withPersonalTeam()->create();
    $otherServer = Server::factory()->ready()->create(['team_id' => $other->current_team_id]);
    $session = openTerminalSession($otherServer, $other);

    $this->actingAs($this->owner)->put("/teams/{$this->team->ulid}/web-terminal", ['enabled' => false]);

    expect(app(TerminalMailbox::class)->drain($session->ulid))->toBe([]);
});
