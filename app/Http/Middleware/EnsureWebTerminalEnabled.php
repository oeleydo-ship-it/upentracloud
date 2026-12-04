<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domains\Applications\Models\Application;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\TerminalSession;
use App\Domains\Teams\Models\Team;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses terminals, keystrokes and one-shot consoles when the team that owns the server
 * (or app, or terminal session) has turned the web terminal off.
 */
class EnsureWebTerminalEnabled
{
    public const MESSAGE = 'The web terminal is turned off for this team. An owner or admin can turn it on in Team settings.';

    public function handle(Request $request, Closure $next): Response
    {
        $teamId = $this->teamId($request);

        $team = $teamId !== null ? Team::query()->find($teamId) : null;

        if ($team !== null && ! $team->web_terminal_enabled) {
            return response()->json(['error' => self::MESSAGE], 403);
        }

        return $next($request);
    }

    private function teamId(Request $request): ?int
    {
        $server = $request->route('server');
        $app = $request->route('app');
        $session = $request->route('session');

        return match (true) {
            $server instanceof Server => $server->team_id,
            $app instanceof Application => $app->team_id,
            is_string($session) => TerminalSession::withoutTeamScope()->where('ulid', $session)->value('team_id'),
            default => null,
        };
    }
}
