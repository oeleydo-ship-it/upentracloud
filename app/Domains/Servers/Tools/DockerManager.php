<?php

declare(strict_types=1);

namespace App\Domains\Servers\Tools;

use App\Domains\Servers\Models\Server;
use App\Domains\Shared\Support\Shell;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Exceptions\SshException;

/** Docker on a server: containers, images, volumes and disk use, plus a few safe actions. */
final class DockerManager
{
    public const CONTAINER_ACTIONS = ['start', 'stop', 'restart', 'remove'];

    public const PRUNE = ['images' => 'docker image prune -f', 'build-cache' => 'docker builder prune -f'];

    public function __construct(private readonly SshService $ssh) {}

    /**
     * @return array{installed: bool, containers: list<array<string, mixed>>, images: list<array<string, mixed>>, volumes: list<array<string, mixed>>, disk: list<array<string, mixed>>}
     *
     * @throws SshException
     */
    public function inspect(Server $server): array
    {
        $script = implode("\n", [
            "if ! command -v docker >/dev/null 2>&1; then echo 'DOCKER_MISSING'; exit 0; fi",
            "docker ps -a --no-trunc --format '{{json .}}' | sed 's/^/C:/'",
            "docker images --format '{{json .}}' | sed 's/^/I:/'",
            "docker volume ls --format '{{json .}}' | sed 's/^/V:/'",
            "docker system df --format '{{json .}}' | sed 's/^/D:/'",
        ]);

        $out = $this->ssh->execute($server, $script, timeout: 45)->output;
        $installed = ! str_contains($out, 'DOCKER_MISSING');

        // What the sidebar's Docker item goes by: kept in step with what is really on the server.
        if ($installed !== ($server->docker_installed_at !== null)) {
            $server->forceFill(['docker_installed_at' => $installed ? now() : null])->save();
        }

        if (! $installed) {
            return ['installed' => false, 'containers' => [], 'images' => [], 'volumes' => [], 'disk' => []];
        }

        $sections = ['C' => [], 'I' => [], 'V' => [], 'D' => []];
        foreach (preg_split('/\r?\n/', $out) ?: [] as $line) {
            if (preg_match('/^([CIVD]):(\{.*\})$/', $line, $m) === 1) {
                $row = json_decode($m[2], true);
                if (is_array($row)) {
                    $sections[$m[1]][] = $row;
                }
            }
        }

        return [
            'installed' => true,
            'containers' => array_map(fn (array $c) => [
                'id' => substr((string) ($c['ID'] ?? ''), 0, 12),
                'name' => (string) ($c['Names'] ?? ''),
                'image' => (string) ($c['Image'] ?? ''),
                'state' => (string) ($c['State'] ?? ''),
                'status' => (string) ($c['Status'] ?? ''),
                'ports' => (string) ($c['Ports'] ?? ''),
                'created' => (string) ($c['CreatedAt'] ?? ''),
                'project' => self::label((string) ($c['Labels'] ?? ''), 'com.docker.compose.project'),
            ], $sections['C']),
            'images' => array_map(fn (array $i) => [
                'id' => (string) ($i['ID'] ?? ''),
                'repository' => (string) ($i['Repository'] ?? ''),
                'tag' => (string) ($i['Tag'] ?? ''),
                'size' => (string) ($i['Size'] ?? ''),
                'created' => (string) ($i['CreatedSince'] ?? ''),
            ], $sections['I']),
            'volumes' => array_map(fn (array $v) => [
                'name' => (string) ($v['Name'] ?? ''),
                'driver' => (string) ($v['Driver'] ?? ''),
            ], $sections['V']),
            'disk' => array_map(fn (array $d) => [
                'type' => (string) ($d['Type'] ?? ''),
                'total' => (string) ($d['TotalCount'] ?? ''),
                'active' => (string) ($d['Active'] ?? ''),
                'size' => (string) ($d['Size'] ?? ''),
                'reclaimable' => (string) ($d['Reclaimable'] ?? ''),
            ], $sections['D']),
        ];
    }

    /** @throws SshException|FileException */
    public function container(Server $server, string $id, string $action): string
    {
        self::validateId($id);
        if (! in_array($action, self::CONTAINER_ACTIONS, true)) {
            throw new FileException('Unknown container action.');
        }

        $quoted = Shell::quote($id);
        $command = $action === 'remove'
            // Only stopped containers: a running one has to be stopped first, on purpose.
            ? "if [ \"\$(docker inspect -f '{{.State.Running}}' {$quoted})\" = true ]; then echo 'Stop the container before removing it.'; exit 3; fi; docker rm {$quoted}"
            : "docker {$action} {$quoted}";

        $result = $this->ssh->execute($server, $command.' 2>&1', timeout: 90);
        if ($result->exitCode !== 0) {
            throw new FileException(trim($result->output) !== '' ? trim($result->output) : "docker {$action} failed.");
        }

        return trim($result->output);
    }

    /** @throws SshException|FileException */
    public function prune(Server $server, string $what): string
    {
        $command = self::PRUNE[$what] ?? throw new FileException('Unknown prune target.');
        $result = $this->ssh->execute($server, $command.' 2>&1', timeout: 300);

        return trim($result->output);
    }

    /** @throws SshException|FileException */
    public function logs(Server $server, string $id, int $lines = 200): string
    {
        self::validateId($id);

        return $this->ssh->execute($server, 'docker logs --timestamps --tail '.max(10, min(1000, $lines)).' '.Shell::quote($id).' 2>&1', timeout: 30)->output;
    }

    /** Container IDs or names only. */
    public static function validateId(string $id): void
    {
        if (preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,127}$/', $id) !== 1) {
            throw new FileException('That is not a container ID or name.');
        }
    }

    private static function label(string $labels, string $key): ?string
    {
        foreach (explode(',', $labels) as $pair) {
            [$k, $v] = array_pad(explode('=', $pair, 2), 2, null);
            if ($k === $key) {
                return $v;
            }
        }

        return null;
    }
}
