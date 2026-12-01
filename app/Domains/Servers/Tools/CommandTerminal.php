<?php

declare(strict_types=1);

namespace App\Domains\Servers\Tools;

use App\Domains\Servers\Models\Server;
use App\Domains\Shared\Support\Shell;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Exceptions\SshException;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * A command terminal: one command at a time as root, with the working directory kept
 * between commands (per user and server, 12 hours). Not a PTY: full-screen and
 * interactive programs don't work; stdin is closed.
 */
final class CommandTerminal
{
    public const TIMEOUT = 120;

    public const MAX_OUTPUT = 262144;

    private const MARKER = '__UPENTRA_CWD__';

    public function __construct(private readonly SshService $ssh) {}

    public static function cwdKey(Server $server, User $user): string
    {
        return "terminal:cwd:{$server->id}:{$user->id}";
    }

    public function cwd(Server $server, User $user): string
    {
        $cwd = Cache::get(self::cwdKey($server, $user));

        return is_string($cwd) && $cwd !== '' ? $cwd : '/root';
    }

    /**
     * @return array{output: string, exitCode: int, cwd: string, truncated: bool, timedOut: bool}
     *
     * @throws SshException
     */
    public function run(Server $server, User $user, string $command): array
    {
        $cwd = $this->cwd($server, $user);

        // Run in the saved directory (falling back to /root), then print where the command left us.
        $script = 'cd '.Shell::quote($cwd).' 2>/dev/null || cd /root; '
            .'exec </dev/null; '
            // A group, not a subshell, so `cd` carries over; a command that exits ends the shell
            // before the marker, and the saved directory then stays as it was.
            .'{ '.$command."\n} 2>&1; code=\$?; printf '\\n".self::MARKER."%s\\n' \"\$(pwd)\"; exit \$code";

        $result = $this->ssh->execute($server, 'bash -c '.Shell::quote($script), timeout: self::TIMEOUT);
        $output = $result->output;

        $newCwd = $cwd;
        $at = strrpos($output, self::MARKER);
        if ($at !== false) {
            $newCwd = trim(substr($output, $at + strlen(self::MARKER)));
            $output = rtrim(substr($output, 0, $at), "\n");
        }
        if ($newCwd !== '' && str_starts_with($newCwd, '/')) {
            Cache::put(self::cwdKey($server, $user), $newCwd, now()->addHours(12));
        }

        $truncated = strlen($output) > self::MAX_OUTPUT;

        return [
            'output' => $truncated ? substr($output, -self::MAX_OUTPUT) : $output,
            'exitCode' => $result->exitCode,
            'cwd' => $newCwd,
            'truncated' => $truncated,
            'timedOut' => $result->timedOut,
        ];
    }
}
