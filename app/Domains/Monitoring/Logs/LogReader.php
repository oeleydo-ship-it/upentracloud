<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Logs;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Scheduling\Models\Worker;
use App\Domains\Servers\Models\Server;
use App\Domains\Shared\Support\Shell;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Exceptions\SshException;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * Reads one log live over SSH and filters it on the server: optional "since", level and
 * text search first, then the last N lines. Nothing is stored in the panel. Every value
 * that reaches the shell is quoted; the search is a fixed string (grep -F).
 */
final class LogReader
{
    /** Lines read from the end of a file before filtering. */
    public const SCAN_LINES = 5000;

    public const MAX_BYTES = 524288;

    public const LEVELS = ['all', 'warning', 'error'];

    /**
     * Server-wide sources. `journal` sources go through journalctl (level and since are
     * native); `file` sources are tailed; `dated` files start lines with an ISO-like time.
     */
    public const SERVER_SOURCES = [
        'nginx_error' => ['label' => 'Nginx errors', 'file' => '/var/log/nginx/error.log', 'dated' => true],
        'nginx_access' => ['label' => 'Nginx access', 'file' => '/var/log/nginx/access.log', 'dated' => false],
        'php_fpm' => ['label' => 'PHP-FPM', 'file' => '/var/log/php8.4-fpm.log', 'dated' => false],
        'mysql' => ['label' => 'MySQL', 'file' => '/var/log/mysql/error.log', 'dated' => true],
        'postgres' => ['label' => 'PostgreSQL', 'glob' => '/var/log/postgresql/postgresql-*-main.log', 'dated' => true],
        'redis' => ['label' => 'Redis', 'file' => '/var/log/redis/redis-server.log', 'dated' => false],
        'supervisor' => ['label' => 'Supervisor', 'file' => '/var/log/supervisor/supervisord.log', 'dated' => true],
        'docker' => ['label' => 'Docker daemon', 'unit' => 'docker'],
        'system' => ['label' => 'System journal', 'unit' => null],
    ];

    public const APP_SOURCES = [
        'app' => 'Application',
        'app_nginx_error' => 'Site nginx errors',
        'app_nginx_access' => 'Site nginx access',
    ];

    public function __construct(private readonly SshService $ssh) {}

    /**
     * @return array{content: string, truncated: bool, supportsSince: bool}
     *
     * @throws SshException
     */
    public function read(Server $server, LogTarget $target, LogFilters $filters): array
    {
        [$command, $supportsSince] = $this->command($target, $filters);
        $output = $this->ssh->execute($server, $command, timeout: 30)->output;

        $truncated = strlen($output) > self::MAX_BYTES;
        if ($truncated) {
            $output = substr($output, -self::MAX_BYTES);
        }

        return ['content' => $output, 'truncated' => $truncated, 'supportsSince' => $supportsSince];
    }

    /**
     * The shell command for a target and its filters, and whether "since" could be applied.
     *
     * @return array{0: string, 1: bool}
     */
    public function command(LogTarget $target, LogFilters $filters): array
    {
        return match ($target->kind) {
            'server' => $this->serverSource($target->source, $filters),
            'app' => $this->appSource($target->app ?? throw new InvalidArgumentException('App missing.'), $target->source, $filters),
            'worker' => $this->file(self::workerLog($target->worker ?? throw new InvalidArgumentException('Worker missing.')), true, $filters),
            default => throw new InvalidArgumentException("Unknown log target {$target->kind}."),
        };
    }

    public static function workerLog(Worker $worker): string
    {
        return "/home/upentra/.upentra/workers/{$worker->id}.log";
    }

    /** @return array{0: string, 1: bool} */
    private function serverSource(string $source, LogFilters $filters): array
    {
        $spec = self::SERVER_SOURCES[$source] ?? throw new InvalidArgumentException("Unknown log source {$source}.");

        if (array_key_exists('unit', $spec)) {
            return [$this->journal($spec['unit'], $filters), true];
        }

        if (isset($spec['glob'])) {
            // Newest matching file; the glob itself is a constant, never user input.
            $pick = 'f=$(ls -1t '.$spec['glob'].' 2>/dev/null | head -n1); [ -n "$f" ] || { echo "(No log file found.)"; exit 0; }';

            return [$pick.'; '.$this->filePipeline('"$f"', $spec['dated'], $filters), $spec['dated']];
        }

        return $this->file($spec['file'], $spec['dated'], $filters);
    }

    /** @return array{0: string, 1: bool} */
    private function appSource(Application $app, string $source, LogFilters $filters): array
    {
        return match ($source) {
            'app_nginx_error' => $this->file("/var/log/nginx/upentra-{$app->slug}.error.log", true, $filters),
            'app_nginx_access' => $this->file("/var/log/nginx/upentra-{$app->slug}.access.log", false, $filters),
            'app' => self::usesDocker($app)
                ? [$this->docker($app, $filters), true]
                : $this->file($app->path().'/shared/storage/logs/laravel.log', true, $filters),
            default => throw new InvalidArgumentException("Unknown app log source {$source}."),
        };
    }

    public static function usesDocker(Application $app): bool
    {
        return $app->isTemplate() || ($app->effectiveType() ?? $app->type) === AppType::Docker;
    }

    /** @return array{0: string, 1: bool} */
    private function file(string $path, bool $dated, LogFilters $filters): array
    {
        $quoted = Shell::quote($path);

        return ["if [ ! -e {$quoted} ]; then echo \"(No log file at {$path} yet.)\"; exit 0; fi; ".$this->filePipeline($quoted, $dated, $filters), $dated];
    }

    private function filePipeline(string $quotedPath, bool $dated, LogFilters $filters): string
    {
        $parts = ['tail -n '.self::SCAN_LINES." {$quotedPath}"];

        if ($dated && $filters->since !== null) {
            $parts[] = self::sinceAwk($filters->since);
        }

        $parts = [...$parts, ...$this->textFilters($filters, levelByPattern: true)];

        return implode(' | ', $parts).' | tail -n '.$filters->lines;
    }

    private function journal(?string $unit, LogFilters $filters): string
    {
        $cmd = 'journalctl --no-pager -o short-iso -n '.self::SCAN_LINES;
        if ($unit !== null) {
            $cmd .= ' -u '.Shell::quote($unit);
        }
        if ($filters->level !== 'all') {
            $cmd .= ' -p '.($filters->level === 'error' ? 'err' : 'warning');
        }
        if ($filters->since !== null) {
            $cmd .= ' --since '.Shell::quote($filters->since->format('Y-m-d H:i:s'));
        }

        return implode(' | ', [$cmd.' 2>&1', ...$this->textFilters($filters, levelByPattern: false)]).' | tail -n '.$filters->lines;
    }

    /** Every container of the app's compose project, each line prefixed with its container. */
    private function docker(Application $app, LogFilters $filters): string
    {
        $label = Shell::quote('label=com.docker.compose.project='.$app->composeProject($app->active_color));
        $since = $filters->since !== null ? ' --since '.Shell::quote($filters->since->format('Y-m-d\TH:i:s')) : '';
        $collect = "for c in \$(docker ps -a --filter {$label} --format '{{.Names}}'); do docker logs --timestamps --tail ".self::SCAN_LINES."{$since} \"\$c\" 2>&1 | sed \"s/^/\$c | /\"; done";

        return implode(' | ', ["({$collect})", 'sort -t"|" -k2', ...$this->textFilters($filters, levelByPattern: true)]).' | tail -n '.$filters->lines;
    }

    /**
     * Level (by pattern, for files) and the search text, as pipeline steps. grep exits 1
     * when nothing matches; `|| true` keeps that from looking like a failure.
     *
     * @return list<string>
     */
    private function textFilters(LogFilters $filters, bool $levelByPattern): array
    {
        $steps = [];

        if ($levelByPattern && $filters->level !== 'all') {
            $pattern = $filters->level === 'error'
                ? 'emerg|alert|crit|error|fatal|panic|exception|\.ERROR|\[err'
                : 'emerg|alert|crit|error|fatal|panic|exception|warn|\.ERROR|\.WARNING|\[err';
            $steps[] = '{ grep -E -i '.Shell::quote($pattern).' || true; }';
        }

        if ($filters->search !== '') {
            $steps[] = '{ grep -F -i -- '.Shell::quote($filters->search).' || true; }';
        }

        return $steps;
    }

    /**
     * Keeps lines at or after $since. A line without a timestamp (a stack trace line)
     * follows the decision for the last line that had one.
     */
    private static function sinceAwk(CarbonInterface $since): string
    {
        $program = 'match($0, /[0-9]{4}[-\/][0-9]{2}[-\/][0-9]{2}[ T][0-9]{2}:[0-9]{2}:[0-9]{2}/) { t = substr($0, RSTART, RLENGTH); gsub(/\//, "-", t); sub(/T/, " ", t); keep = (t >= s) } keep';

        return 'awk -v s='.Shell::quote($since->format('Y-m-d H:i:s')).' '.Shell::quote($program);
    }
}
