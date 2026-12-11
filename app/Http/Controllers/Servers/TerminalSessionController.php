<?php

declare(strict_types=1);

namespace App\Http\Controllers\Servers;

use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Jobs\RunTerminalSession;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\TerminalSession;
use App\Domains\Servers\Terminal\TerminalMailbox;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Interactive terminals: start one (queued relay), send it keystrokes/resizes/heartbeats,
 * close it. Only the member who opened a session can use it.
 */
class TerminalSessionController extends Controller
{
    public const PER_USER = 2;

    public const PER_SERVER = 5;

    /** Raw bytes of keystrokes per request (the browser batches every 20 ms). */
    public const MAX_INPUT = 16384;

    public function store(Request $request, Server $server): JsonResponse
    {
        Gate::authorize('manage', $server);
        $data = $request->validate([
            'cols' => ['required', 'integer', 'min:20', 'max:500'],
            'rows' => ['required', 'integer', 'min:5', 'max:200'],
        ]);

        if ($server->status !== ServerStatus::Ready) {
            return response()->json(['error' => "{$server->name} is not ready."], 422);
        }

        /** @var User $user */
        $user = $request->user();
        self::expireStale();
        $active = fn () => TerminalSession::withoutTeamScope()->whereIn('status', TerminalSession::ACTIVE);

        if ($active()->where('user_id', $user->id)->count() >= self::PER_USER) {
            return response()->json(['error' => 'You already have '.self::PER_USER.' terminals open. Close one first.'], 429);
        }
        if ($active()->where('server_id', $server->id)->count() >= self::PER_SERVER) {
            return response()->json(['error' => self::PER_SERVER." terminals are already open on {$server->name}."], 429);
        }

        $session = new TerminalSession;
        $session->forceFill([
            'team_id' => $server->team_id,
            'server_id' => $server->id,
            'user_id' => $user->id,
            'status' => 'starting',
            'cols' => (int) $data['cols'],
            'rows' => (int) $data['rows'],
        ])->save();

        RunTerminalSession::dispatch($session->id);

        return response()->json(['session' => $session->ulid, 'channel' => "terminal.{$session->ulid}"], 201);
    }

    public function input(Request $request, string $session, TerminalMailbox $mailbox): JsonResponse
    {
        $terminal = $this->mine($request, $session);
        $data = $request->validate([
            't' => ['required', Rule::in(['i', 'r', 'h', 'a'])],
            'd' => ['required_if:t,i', 'nullable', 'string', 'max:'.(int) ceil(self::MAX_INPUT * 4 / 3) + 4],
            'c' => ['required_if:t,r', 'nullable', 'integer', 'min:20', 'max:500'],
            'r' => ['required_if:t,r', 'nullable', 'integer', 'min:5', 'max:200'],
        ]);

        if (! $terminal->isActive()) {
            return response()->json(['error' => 'This terminal is closed.', 'status' => $terminal->status], 410);
        }

        $mailbox->push($terminal->ulid, array_filter($data, fn ($v) => $v !== null));

        return response()->json(['ok' => true]);
    }

    public function destroy(Request $request, string $session, TerminalMailbox $mailbox): JsonResponse
    {
        $terminal = $this->mine($request, $session);

        if ($terminal->isActive()) {
            $mailbox->push($terminal->ulid, ['t' => 'x']);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Sessions whose worker died (killed, deployed over) never close themselves: a session still
     * starting after 2 minutes, or open without a sign of life (touched every minute) for 3, is failed.
     */
    public static function expireStale(): void
    {
        TerminalSession::withoutTeamScope()
            ->where(fn ($q) => $q
                ->where(fn ($s) => $s->where('status', 'starting')->where('created_at', '<', now()->subMinutes(2)))
                ->orWhere(fn ($o) => $o->where('status', 'open')->where('updated_at', '<', now()->subMinutes(3))))
            ->update(['status' => 'failed', 'ended_at' => now(), 'end_reason' => 'The terminal worker stopped.']);
    }

    /** The caller's own session, only while they still have manage permission on the server. */
    private function mine(Request $request, string $ulid): TerminalSession
    {
        /** @var User $user */
        $user = $request->user();

        $terminal = TerminalSession::withoutTeamScope()
            ->with('server')
            ->where('ulid', $ulid)
            ->where('user_id', $user->id)
            ->firstOrFail();

        if ($terminal->server === null || ! Gate::forUser($user)->allows('manage', $terminal->server)) {
            abort(403, 'You no longer have permission to manage this server.');
        }

        return $terminal;
    }
}
