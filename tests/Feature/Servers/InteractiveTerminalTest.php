<?php

declare(strict_types=1);

use App\Domains\Audit\Models\AuditLog;
use App\Domains\Servers\Events\TerminalOutput;
use App\Domains\Servers\Jobs\RunTerminalSession;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\TerminalSession;
use App\Domains\Servers\Terminal\TerminalMailbox;
use App\Domains\Servers\Terminal\TerminalRelay;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    confirmedIdentity(); // these tests are about other things than the step-up check
    $this->ssh = FakeSshService::install();
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->server = Server::factory()->ready()->create(['team_id' => $this->owner->current_team_id, 'name' => 'web-1']);
});

function terminalFor(object $test, array $attributes = []): TerminalSession
{
    $session = new TerminalSession;
    $session->forceFill([
        'team_id' => $test->server->team_id, 'server_id' => $test->server->id, 'user_id' => $test->owner->id,
        'status' => 'starting', 'cols' => 120, 'rows' => 30, ...$attributes,
    ])->save();

    return $session;
}

/** Output events broadcast for a session, decoded. */
function terminalEvents(): array
{
    return collect(Event::dispatched(TerminalOutput::class))->map(fn (array $e) => [
        'kind' => $e[0]->kind, 'data' => base64_decode($e[0]->data), 'message' => $e[0]->message, 'seq' => $e[0]->seq,
    ])->all();
}

/* --------------------------------------------------------------- http */

it('starts a terminal for managers on the terminals queue and limits how many', function () {
    Queue::fake();

    $this->actingAs($this->owner)->postJson(route('terminal-sessions.store', $this->server->ulid), ['cols' => 120, 'rows' => 30])
        ->assertCreated()->assertJsonStructure(['session', 'channel']);
    Queue::assertPushedOn('terminals', RunTerminalSession::class);

    $this->actingAs($this->owner)->postJson(route('terminal-sessions.store', $this->server->ulid), ['cols' => 120, 'rows' => 30])->assertCreated();
    $this->actingAs($this->owner)->postJson(route('terminal-sessions.store', $this->server->ulid), ['cols' => 120, 'rows' => 30])
        ->assertStatus(429)->assertJsonPath('error', 'You already have 2 terminals open. Close one first.');

    foreach ([TeamRole::Operator, TeamRole::Developer, TeamRole::Viewer] as $role) {
        $this->actingAs(serverMember($this->server, $role))
            ->postJson(route('terminal-sessions.store', $this->server->ulid), ['cols' => 80, 'rows' => 24])->assertForbidden();
    }
});

it('only lets the owner of a session send input or close it', function () {
    $session = terminalFor($this);
    $mailbox = app(TerminalMailbox::class);
    $other = serverMember($this->server, TeamRole::Admin);

    $this->actingAs($other)->postJson(route('terminal-sessions.input', $session->ulid), ['t' => 'i', 'd' => base64_encode('id')])->assertNotFound();
    $this->actingAs($this->owner)->postJson(route('terminal-sessions.input', $session->ulid), ['t' => 'i', 'd' => base64_encode("ls\r")])->assertOk();
    $this->actingAs($this->owner)->postJson(route('terminal-sessions.input', $session->ulid), ['t' => 'r', 'c' => 100, 'r' => 40])->assertOk();
    $this->actingAs($this->owner)->postJson(route('terminal-sessions.input', $session->ulid), ['t' => 'r', 'c' => 9999, 'r' => 40])->assertUnprocessable();
    $this->actingAs($this->owner)->deleteJson(route('terminal-sessions.destroy', $session->ulid))->assertOk();

    expect($mailbox->drain($session->ulid))->toBe([
        ['t' => 'i', 'd' => base64_encode("ls\r")],
        ['t' => 'r', 'c' => 100, 'r' => 40],
        ['t' => 'x'],
    ]);

    $session->forceFill(['status' => 'closed'])->save();
    $this->actingAs($this->owner)->postJson(route('terminal-sessions.input', $session->ulid), ['t' => 'h'])->assertStatus(410);
});

/* -------------------------------------------------------------- relay */

it('relays keystrokes to the shell and streams its output in order', function () {
    Event::fake([TerminalOutput::class]);
    $session = terminalFor($this);
    $mailbox = app(TerminalMailbox::class);
    $mailbox->push($session->ulid, ['t' => 'r', 'c' => 100, 'r' => 40]);
    $mailbox->push($session->ulid, ['t' => 'a']);
    $mailbox->push($session->ulid, ['t' => 'i', 'd' => base64_encode("uptime\r")]);

    // The shell answers once, then exits.
    $this->ssh->shellOutput = ['root@web-1:~# ', " 10:00:00 up 3 days\r\n", ''];
    $this->ssh->shellExits = true;

    app(TerminalRelay::class)->run($session->fresh(), maxLoops: 50);

    $shell = $this->ssh->shells[0];
    expect([$shell->cols, $shell->rows])->toBe([100, 40]) // the resize sent before attach is used
        ->and($shell->written)->toBe(["uptime\r"])
        ->and($shell->closed)->toBeTrue();

    $events = terminalEvents();
    // Output that arrives back to back is sent as one message.
    expect(array_column($events, 'kind'))->toBe(['ready', 'output', 'ended'])
        ->and($events[1]['data'])->toBe('root@web-1:~#  10:00:00 up 3 days
')
        ->and($events[2]['message'])->toBe('The shell exited.')
        ->and(array_column($events, 'seq'))->toBe([0, 1, 2]);

    expect($session->fresh())->status->toBe('closed')->end_reason->toBe('The shell exited.');
    expect(AuditLog::query()->whereIn('action', ['server.terminal_opened', 'server.terminal_closed'])->count())->toBe(2);
});

it('gives up when the browser never attaches and ends when heartbeats stop', function () {
    Event::fake([TerminalOutput::class]);
    Date::setTestNow('2026-12-01 10:00:00');

    $never = terminalFor($this);
    // Time moves past the attach window while the relay waits.
    Date::setTestNow('2026-12-01 10:00:30');
    app(TerminalRelay::class)->run($never, maxLoops: 3);
    expect($never->fresh())->status->toBe('failed')->end_reason->toBe('The browser never connected.');
    expect($this->ssh->shells)->toBeEmpty();

    Date::setTestNow('2026-12-01 11:00:00');
    $quiet = terminalFor($this);
    app(TerminalMailbox::class)->push($quiet->ulid, ['t' => 'a']);
    // A silent shell; each read moves the clock 40 s on, so heartbeats (none come) run out.
    $this->ssh->onShellRead = fn () => Date::setTestNow(Date::now()->addSeconds(40));
    $relay = app(TerminalRelay::class);
    $relay->run($quiet, maxLoops: 20);

    expect($quiet->fresh())->status->toBe('closed')->end_reason->toBe('The browser tab went away.');
});

it('splits large output into 8 KB messages', function () {
    Event::fake([TerminalOutput::class]);
    $session = terminalFor($this);
    app(TerminalMailbox::class)->push($session->ulid, ['t' => 'a']);
    $this->ssh->shellOutput = [str_repeat('x', 20000), ''];
    $this->ssh->shellExits = true;

    app(TerminalRelay::class)->run($session, maxLoops: 10);

    $sizes = array_map(fn ($e) => strlen($e['data']), array_values(array_filter(terminalEvents(), fn ($e) => $e['kind'] === 'output')));
    expect($sizes)->toBe([8192, 8192, 3616]);
});
