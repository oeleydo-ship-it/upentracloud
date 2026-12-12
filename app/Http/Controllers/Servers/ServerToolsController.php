<?php

declare(strict_types=1);

namespace App\Http\Controllers\Servers;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Jobs\InstallDocker;
use App\Domains\Servers\Jobs\InstallPhpExtension;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Tools\CommandTerminal;
use App\Domains\Servers\Tools\DockerManager;
use App\Domains\Servers\Tools\FileException;
use App\Domains\Servers\Tools\FileManager;
use App\Domains\Servers\Tools\PhpManager;
use App\Domains\Ssh\Exceptions\SshException;
use App\Http\Controllers\Controller;
use App\Models\User;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Server tools: file manager, command terminal, PHP and Docker. Files and the terminal
 * need `manage` (they reach secrets and run anything as root); Docker container
 * start/stop/restart needs `operate`; reading Docker and PHP state needs `view`.
 */
class ServerToolsController extends Controller
{
    public function show(Request $request, Server $server, CommandTerminal $terminal): Response
    {
        Gate::authorize('view', $server);
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('servers/tools', [
            'server' => ['ulid' => $server->ulid, 'name' => $server->name, 'ipv4' => $server->ipv4, 'ready' => $server->status === ServerStatus::Ready],
            'can' => ['manage' => Gate::allows('manage', $server), 'operate' => Gate::allows('operate', $server)],
            'roots' => collect(FileManager::ROOTS)->map(fn (bool $writable, string $path) => ['path' => $path, 'writable' => $writable])->values()->all(),
            'terminalCwd' => Gate::allows('manage', $server) ? $terminal->cwd($server, $user) : null,
            'phpSettings' => array_keys(PhpManager::SETTINGS),
            'phpExtensions' => PhpManager::EXTENSIONS,
            'tab' => $request->string('tab')->toString() ?: 'files',
        ]);
    }

    /* ------------------------------------------------------------- files */

    public function files(Request $request, Server $server, FileManager $files): JsonResponse
    {
        return $this->guarded($server, 'manage', fn () => $files->list($server, (string) $request->query('path', '/home/upentra')));
    }

    public function readFile(Request $request, Server $server, FileManager $files): JsonResponse
    {
        return $this->guarded($server, 'manage', fn () => $files->read($server, (string) $request->query('path', '')));
    }

    public function downloadFile(Request $request, Server $server, FileManager $files, AuditLogger $audit): HttpResponse
    {
        Gate::authorize('manage', $server);

        try {
            $file = $files->download($server, (string) $request->query('path', ''));
        } catch (FileException|SshException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        $audit->record('server.file_downloaded', $server, ['path' => (string) $request->query('path')]);

        return response()->streamDownload(fn () => print ($file['content']), $file['name'], [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function writeFile(Request $request, Server $server, FileManager $files, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate(['path' => ['required', 'string', 'max:1024'], 'content' => ['present', 'nullable', 'string', 'max:'.FileManager::MAX_EDIT_BYTES]]);

        // The global TrimStrings / empty-to-null middleware would change the file (trailing
        // newline, leading spaces), so the content is taken from the raw JSON body.
        $raw = json_decode($request->getContent(), true);
        $content = is_array($raw) && is_string($raw['content'] ?? null) ? $raw['content'] : (string) ($data['content'] ?? '');

        return $this->guarded($server, 'manage', function () use ($server, $files, $audit, $data, $content) {
            $path = $files->write($server, $data['path'], $content);
            $audit->record('server.file_written', $server, ['path' => $path]);

            return ['path' => $path];
        });
    }

    public function uploadFile(Request $request, Server $server, FileManager $files, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'directory' => ['required', 'string', 'max:1024'],
            'file' => ['required', 'file', 'max:'.intdiv(FileManager::MAX_UPLOAD_BYTES, 1024)],
        ]);
        $upload = $request->file('file');
        $name = basename((string) $upload?->getClientOriginalName());

        if ($upload === null || $name === '' || $name === '.' || $name === '..') {
            return response()->json(['error' => 'That file has no usable name.'], 422);
        }

        return $this->guarded($server, 'manage', function () use ($server, $files, $audit, $data, $upload, $name) {
            $path = $files->write($server, rtrim($data['directory'], '/').'/'.$name, (string) file_get_contents($upload->getRealPath()));
            $audit->record('server.file_uploaded', $server, ['path' => $path]);

            return ['path' => $path];
        });
    }

    public function makeDirectory(Request $request, Server $server, FileManager $files, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate(['path' => ['required', 'string', 'max:1024']]);

        return $this->guarded($server, 'manage', function () use ($server, $files, $audit, $data) {
            $path = $files->makeDirectory($server, $data['path']);
            $audit->record('server.directory_created', $server, ['path' => $path]);

            return ['path' => $path];
        });
    }

    public function moveFile(Request $request, Server $server, FileManager $files, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate(['from' => ['required', 'string', 'max:1024'], 'to' => ['required', 'string', 'max:1024']]);

        return $this->guarded($server, 'manage', function () use ($server, $files, $audit, $data) {
            $path = $files->move($server, $data['from'], $data['to']);
            $audit->record('server.file_moved', $server, ['from' => $data['from'], 'to' => $path]);

            return ['path' => $path];
        });
    }

    public function deleteFile(Request $request, Server $server, FileManager $files, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate(['path' => ['required', 'string', 'max:1024'], 'recursive' => ['sometimes', 'boolean']]);

        return $this->guarded($server, 'manage', function () use ($server, $files, $audit, $data) {
            $path = $files->delete($server, $data['path'], (bool) ($data['recursive'] ?? false));
            $audit->record('server.file_deleted', $server, ['path' => $path, 'recursive' => (bool) ($data['recursive'] ?? false)]);

            return ['path' => $path];
        });
    }

    /* ---------------------------------------------------------- terminal */

    public function terminal(Request $request, Server $server, CommandTerminal $terminal, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate(['command' => ['required', 'string', 'max:2000']]);
        /** @var User $user */
        $user = $request->user();

        return $this->guarded($server, 'manage', function () use ($server, $terminal, $audit, $data, $user) {
            $audit->record('server.terminal_command', $server, ['command' => $data['command']]);

            return $terminal->run($server, $user, $data['command']);
        });
    }

    /* --------------------------------------------------------------- php */

    public function php(Server $server, PhpManager $php): JsonResponse
    {
        return $this->guarded($server, 'view', fn () => $php->inspect($server));
    }

    public function phpSettings(Request $request, Server $server, PhpManager $php, AuditLogger $audit): JsonResponse
    {
        $rules = [];
        foreach (PhpManager::SETTINGS as $key => $pattern) {
            $rules[$key] = ['nullable', 'string', 'max:10', "regex:{$pattern}"];
        }
        $data = array_filter($request->validate($rules), fn ($v) => $v !== null && $v !== '');

        return $this->guarded($server, 'manage', function () use ($server, $php, $audit, $data) {
            $result = $php->saveSettings($server, $data);
            if (! $result['ok']) {
                throw new FileException('PHP-FPM rejected the settings, so the previous ones were kept. '.mb_substr($result['output'], 0, 300));
            }
            $audit->record('server.php_settings_updated', $server, $data);

            return ['saved' => $data];
        });
    }

    public function phpExtension(Request $request, Server $server, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate(['extension' => ['required', Rule::in(PhpManager::EXTENSIONS)]]);
        Gate::authorize('manage', $server);
        $this->ensureReady($server);

        /** @var User $user */
        $user = $request->user();
        InstallPhpExtension::dispatch($server->id, $data['extension'], $user->id);
        $audit->record('server.php_extension_install', $server, ['extension' => $data['extension']]);

        return response()->json(['queued' => true]);
    }

    /* ------------------------------------------------------------ docker */

    public function docker(Server $server, DockerManager $docker): JsonResponse
    {
        return $this->guarded($server, 'view', fn () => $docker->inspect($server));
    }

    /** Docker Engine for a server without it, as a queued server task. */
    public function dockerInstall(Request $request, Server $server, AuditLogger $audit): JsonResponse
    {
        Gate::authorize('manage', $server);
        $this->ensureReady($server);

        /** @var User $user */
        $user = $request->user();
        InstallDocker::dispatch($server->id, $user->id);
        $audit->record('server.docker_install', $server);

        return response()->json(['queued' => true]);
    }

    public function dockerContainer(Server $server, string $container, string $action, DockerManager $docker, AuditLogger $audit): JsonResponse
    {
        return $this->guarded($server, $action === 'remove' ? 'manage' : 'operate', function () use ($server, $container, $action, $docker, $audit) {
            $output = $docker->container($server, $container, $action);
            $audit->record('server.docker_container_'.$action, $server, ['container' => $container]);

            return ['output' => $output];
        });
    }

    public function dockerPrune(Server $server, string $what, DockerManager $docker, AuditLogger $audit): JsonResponse
    {
        return $this->guarded($server, 'manage', function () use ($server, $what, $docker, $audit) {
            $output = $docker->prune($server, $what);
            $audit->record('server.docker_pruned', $server, ['what' => $what]);

            return ['output' => $output];
        });
    }

    public function dockerLogs(Request $request, Server $server, string $container, DockerManager $docker): JsonResponse
    {
        return $this->guarded($server, 'view', fn () => ['content' => $docker->logs($server, $container, (int) $request->query('lines', 200))]);
    }

    /* ----------------------------------------------------------- helpers */

    /** Authorize, require a ready server, run, and turn tool errors into a 422 with the message. */
    private function guarded(Server $server, string $ability, Closure $action): JsonResponse
    {
        Gate::authorize($ability, $server);
        $this->ensureReady($server);

        try {
            return response()->json($action());
        } catch (FileException|SshException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    private function ensureReady(Server $server): void
    {
        if ($server->status !== ServerStatus::Ready) {
            abort(response()->json(['error' => "{$server->name} is not ready."], 422));
        }
    }
}
