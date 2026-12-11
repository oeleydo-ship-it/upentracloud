<?php

declare(strict_types=1);

namespace App\Http\Controllers\Apps;

use App\Domains\Applications\Actions\CloneApplication;
use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Services\AppDashboards;
use App\Domains\Applications\Services\LaravelAppSetup;
use App\Domains\Applications\Services\LaravelServiceStatus;
use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Databases\Enums\DatabaseEngine;
use App\Domains\Databases\Services\AppDatabaseProvisioner;
use App\Domains\Deployments\Actions\QueueDeployment;
use App\Domains\Deployments\Services\ReleaseHistory;
use App\Domains\Marketplace\Actions\ReapplyTemplate;
use App\Domains\Marketplace\Services\ComposeRenderer;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Shared\Support\Shell;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Exceptions\SshException;
use App\Domains\Teams\Models\Team;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class AppRuntimeController extends Controller
{
    /**
     * Live container status and disk footprint for a deployed application.
     */
    public function containers(Application $app, SshService $ssh): JsonResponse
    {
        Gate::authorize('view', $app);

        if ($app->server->status !== ServerStatus::Ready) {
            return response()->json([
                'containers' => [],
                'diskUsage' => null,
                'usesDocker' => $this->usesDocker($app),
                'error' => "Server {$app->server->name} is not ready.",
            ]);
        }

        $usesDocker = $this->usesDocker($app);
        $appPath = Shell::quote($app->path());
        $project = Shell::quote($app->composeProject($app->active_color));

        $cmd = $usesDocker
            ? "du -sh {$appPath} 2>/dev/null | cut -f1; echo '---CONTAINERS---'; docker ps -a --filter label=com.docker.compose.project={$project} --format '{{.ID}}\t{{.Names}}\t{{.Image}}\t{{.Status}}\t{{.State}}\t{{.Ports}}' 2>/dev/null"
            : "du -sh {$appPath} 2>/dev/null | cut -f1; echo '---CONTAINERS---'; systemctl is-active nginx php8.4-fpm 2>/dev/null || true";

        try {
            $result = $ssh->execute($app->server, $cmd, timeout: 20);
        } catch (SshException $e) {
            return response()->json([
                'containers' => [],
                'diskUsage' => null,
                'usesDocker' => $usesDocker,
                'error' => $e->getMessage(),
            ], 422);
        }

        $parts = explode('---CONTAINERS---', $result->output, 2);
        $diskUsage = trim($parts[0]) !== '' ? trim($parts[0]) : null;
        $rawList = trim($parts[1] ?? '');

        $containers = [];
        if ($usesDocker && $rawList !== '') {
            foreach (preg_split('/\r?\n/', $rawList) ?: [] as $line) {
                if (trim($line) === '') {
                    continue;
                }
                $cols = explode("\t", $line);
                $containers[] = [
                    'id' => $cols[0],
                    'name' => $cols[1] ?? '',
                    'image' => $cols[2] ?? '',
                    'status' => $cols[3] ?? '',
                    'state' => $cols[4] ?? 'unknown',
                    'ports' => $cols[5] ?? '',
                ];
            }
        }

        return response()->json([
            'containers' => $containers,
            'diskUsage' => $diskUsage,
            'usesDocker' => $usesDocker,
        ]);
    }

    /**
     * Lifecycle power actions on a deployed app (restart, stop, start, or pull & update images).
     */
    public function power(Request $request, Application $app, SshService $ssh, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('deploy', $app);

        $data = $request->validate([
            'action' => ['required', Rule::in(['restart', 'stop', 'start', 'pull'])],
        ]);

        if ($app->server->status !== ServerStatus::Ready) {
            throw ValidationException::withMessages(['runtime' => "Server {$app->server->name} must be ready first."]);
        }

        $action = $data['action'];
        if (! in_array($action, ['restart', 'stop', 'start', 'pull'], true)) {
            abort(422);
        }
        $project = Shell::quote($app->composeProject($app->active_color));

        if ($this->usesDocker($app)) {
            $dirPrefix = $this->dockerDirSnippet($app, $project);
            $cmd = match ($action) {
                'restart' => "{$dirPrefix} && docker compose -p {$project} restart 2>&1",
                'stop' => "{$dirPrefix} && docker compose -p {$project} stop 2>&1",
                'start' => "{$dirPrefix} && docker compose -p {$project} up -d 2>&1",
                'pull' => "{$dirPrefix} && docker compose -p {$project} pull 2>&1 && docker compose -p {$project} up -d --remove-orphans 2>&1",
            };
        } else {
            $cmd = match ($action) {
                'restart', 'start' => 'systemctl reload nginx && (systemctl reload php8.4-fpm 2>/dev/null || true)',
                'stop' => "echo 'Use Maintenance Mode in Settings to pause traffic for non-Docker apps.'",
                'pull' => "echo 'Trigger Deploy Now to pull the latest Git commit.'",
            };
        }

        try {
            $res = $ssh->execute($app->server, $cmd, timeout: 180);
            if ($res->exitCode !== 0) {
                throw ValidationException::withMessages([
                    'runtime' => "Action '{$action}' failed: ".trim($res->output),
                ]);
            }
        } catch (SshException $e) {
            throw ValidationException::withMessages(['runtime' => $e->getMessage()]);
        }

        $audit->record("app.{$action}", $app);

        $label = match ($action) {
            'restart' => "{$app->name} restarted.",
            'stop' => "{$app->name} containers stopped.",
            'start' => "{$app->name} containers started.",
            'pull' => "Pulled latest container images and updated {$app->name}.",
        };

        Inertia::flash('toast', ['type' => 'success', 'message' => $label]);

        return back();
    }

    /**
     * Reads live container logs or per-app Nginx access/error logs.
     */
    public function logs(Request $request, Application $app, SshService $ssh): JsonResponse
    {
        Gate::authorize('view', $app);

        $data = $request->validate([
            'source' => ['required', Rule::in(['container', 'nginx_error', 'nginx_access'])],
            'lines' => ['nullable', 'integer', 'min:20', 'max:500'],
        ]);

        $lines = (int) ($data['lines'] ?? 150);
        $source = $data['source'];

        try {
            if ($source === 'container') {
                if (! $this->usesDocker($app)) {
                    $laravelLog = $app->path().'/shared/storage/logs/laravel.log';
                    $content = $ssh->execute(
                        $app->server,
                        'tail -n '.$lines.' '.Shell::quote($laravelLog).' 2>/dev/null || echo "(No application log file found yet.)"',
                        timeout: 20,
                    )->output;
                } else {
                    $project = Shell::quote($app->composeProject($app->active_color));
                    $dirPrefix = $this->dockerDirSnippet($app, $project);
                    $content = $ssh->execute(
                        $app->server,
                        "{$dirPrefix} && docker compose -p {$project} logs --no-color --tail={$lines} 2>&1",
                        timeout: 25,
                    )->output;
                }
            } else {
                $logPath = $source === 'nginx_error'
                    ? "/var/log/nginx/upentra-{$app->slug}.error.log"
                    : "/var/log/nginx/upentra-{$app->slug}.access.log";
                $content = $ssh->execute(
                    $app->server,
                    'tail -n '.$lines.' '.Shell::quote($logPath).' 2>/dev/null || echo "(Log file is empty.)"',
                    timeout: 20,
                )->output;
            }
        } catch (SshException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json(['source' => $source, 'content' => $content]);
    }

    /**
     * Executes a non-interactive command inside the app's primary container or release folder.
     */
    public function console(Request $request, Application $app, SshService $ssh, AuditLogger $audit): JsonResponse
    {
        Gate::authorize('update', $app);

        $data = $request->validate([
            'command' => ['required', 'string', 'max:500'],
        ]);

        $rawCmd = trim($data['command']);
        $quotedCmd = Shell::quote($rawCmd);
        $currentDir = Shell::quote($app->path().'/current');

        if ($this->usesDocker($app)) {
            $project = Shell::quote($app->composeProject($app->active_color));
            $execCmd = "cid=\$(docker ps --filter label=com.docker.compose.project={$project} --format '{{.ID}}\t{{.Names}}\t{{.Image}}' | grep -Ev '(mysql|mariadb|postgres|redis|memcached)' | head -n1 | cut -f1); "
                ."if [ -z \"\$cid\" ]; then cid=\$(docker ps --filter label=com.docker.compose.project={$project} -q | head -n1); fi; "
                ."if [ -z \"\$cid\" ]; then echo 'No running container found for {$app->name}.' >&2; exit 1; fi; "
                ."docker exec \"\$cid\" sh -lc {$quotedCmd} 2>&1";
        } else {
            $execCmd = 'su - upentra -c '.Shell::quote("cd {$currentDir} && {$rawCmd}").' 2>&1';
        }

        try {
            $result = $ssh->execute($app->server, $execCmd, timeout: 45);
        } catch (SshException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        $audit->record('app.console_command', $app, ['command' => $rawCmd]);

        return response()->json([
            'output' => $result->output,
            'exitCode' => $result->exitCode,
        ]);
    }

    /**
     * Checks for upstream Docker image digest updates, Marketplace template version bumps,
     * or new Git commits on the configured branch.
     */
    public function checkUpdates(Application $app, SshService $ssh, ComposeRenderer $renderer): JsonResponse
    {
        Gate::authorize('view', $app);

        if ($app->server->status !== ServerStatus::Ready) {
            return response()->json(['error' => "Server {$app->server->name} is not ready."], 422);
        }

        $app->loadMissing('templateInstall.template');

        $templateUpdate = null;
        if ($app->isTemplate() && $app->templateInstall !== null) {
            $currentVersion = $app->templateInstall->template_version;
            $latestVersion = $app->templateInstall->template->version;
            $templateUpdate = [
                'currentVersion' => $currentVersion,
                'latestVersion' => $latestVersion,
                // A template file can change without a version bump (a fixed compose).
                'hasUpdate' => version_compare($currentVersion, $latestVersion, '<')
                    || $app->templateInstall->compose !== $renderer->compose($app->templateInstall->template),
            ];
        }

        $images = [];
        $gitBehind = 0;
        $usesDocker = $this->usesDocker($app);

        try {
            if ($usesDocker) {
                $project = Shell::quote($app->composeProject($app->active_color));
                $cmd = "docker ps --filter label=com.docker.compose.project={$project} --format '{{.Names}}\t{{.Image}}' | while IFS=\$(printf '\\t') read -r cname cimage; do "
                    ."local_dig=\$(docker image inspect \"\$cimage\" --format '{{index .RepoDigests 0}}' 2>/dev/null | sed 's/.*@//' || true); "
                    ."remote_dig=\$(docker buildx imagetools inspect \"\$cimage\" --format '{{.Manifest.Digest}}' 2>/dev/null || docker manifest inspect -v \"\$cimage\" 2>/dev/null | grep -m1 '\"digest\"' | sed -E 's/.*\"(sha256:[a-f0-9]+)\".*/\\1/' || true); "
                    ."printf '%s\\t%s\\t%s\\t%s\\n' \"\$cname\" \"\$cimage\" \"\$local_dig\" \"\$remote_dig\"; "
                    .'done';

                $res = $ssh->execute($app->server, $cmd, timeout: 45);
                foreach (preg_split('/\r?\n/', trim($res->output)) ?: [] as $line) {
                    if (trim($line) === '') {
                        continue;
                    }
                    $cols = explode("\t", $line);
                    $container = $cols[0];
                    $image = $cols[1] ?? '';
                    $localDigest = ($cols[2] ?? '') !== '' ? $cols[2] : null;
                    $remoteDigest = ($cols[3] ?? '') !== '' ? $cols[3] : null;
                    $hasImgUpdate = $localDigest !== null && $remoteDigest !== null && $localDigest !== $remoteDigest;

                    $images[] = [
                        'container' => $container,
                        'image' => $image,
                        'localDigest' => $localDigest !== null ? substr($localDigest, 0, 19) : null,
                        'remoteDigest' => $remoteDigest !== null ? substr($remoteDigest, 0, 19) : null,
                        'hasUpdate' => $hasImgUpdate,
                    ];
                }
            }

            if (! $app->isTemplate()) {
                $currentDir = Shell::quote($app->path().'/current');
                $branch = Shell::quote($app->branch);
                $gitCmd = "if [ -d {$currentDir}/.git ]; then git -C {$currentDir} fetch origin {$branch} >/dev/null 2>&1 && git -C {$currentDir} rev-list HEAD..origin/{$branch} --count 2>/dev/null || echo 0; else echo 0; fi";
                $gitRes = $ssh->execute($app->server, $gitCmd, timeout: 30);
                $gitBehind = max(0, (int) trim($gitRes->output));
            }
        } catch (SshException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        $imageUpdatesCount = count(array_filter($images, fn (array $img) => $img['hasUpdate']));
        $hasTemplateUpdate = $templateUpdate !== null && $templateUpdate['hasUpdate'];
        $updateAvailable = $hasTemplateUpdate || $imageUpdatesCount > 0 || $gitBehind > 0;

        $parts = [];
        if ($hasTemplateUpdate) {
            $parts[] = "Template v{$templateUpdate['latestVersion']} available (installed v{$templateUpdate['currentVersion']})";
        }
        if ($imageUpdatesCount > 0) {
            $parts[] = "{$imageUpdatesCount} container image update(s) available";
        }
        if ($gitBehind > 0) {
            $parts[] = "{$gitBehind} new commit(s) on {$app->branch}";
        }

        return response()->json([
            'checkedAt' => now()->toIso8601String(),
            'updateAvailable' => $updateAvailable,
            'summary' => $parts !== [] ? implode(' · ', $parts) : 'Up to date — running the latest version.',
            'templateUpdate' => $templateUpdate,
            'images' => $images,
            'gitBehind' => $gitBehind,
        ]);
    }

    /**
     * Pulls latest container images (or deploys a newer template/Git release) when updates are needed.
     */
    public function applyUpdates(
        Request $request,
        Application $app,
        SshService $ssh,
        QueueDeployment $queueDeployment,
        AuditLogger $audit,
        ComposeRenderer $renderer,
        ReapplyTemplate $reapply,
    ): RedirectResponse {
        Gate::authorize('deploy', $app);

        if ($app->server->status !== ServerStatus::Ready) {
            throw ValidationException::withMessages(['runtime' => "Server {$app->server->name} must be ready first."]);
        }

        $app->loadMissing('templateInstall.template');

        if ($app->isTemplate() && $app->templateInstall !== null) {
            $install = $app->templateInstall;
            $template = $install->template;
            if (version_compare($install->template_version, $template->version, '<') || $install->compose !== $renderer->compose($template)) {
                $reapply->handle($app, $request->user());
                Inertia::flash('toast', ['type' => 'success', 'message' => "Updating {$app->name} to {$template->name} {$template->version}."]);

                return back();
            }
        }

        if ($this->usesDocker($app)) {
            $project = Shell::quote($app->composeProject($app->active_color));
            $dirPrefix = $this->dockerDirSnippet($app, $project);
            $cmd = "{$dirPrefix} && docker compose -p {$project} pull 2>&1 && docker compose -p {$project} up -d --remove-orphans 2>&1";

            try {
                $res = $ssh->execute($app->server, $cmd, timeout: 180);
                if ($res->exitCode !== 0) {
                    throw ValidationException::withMessages([
                        'runtime' => 'Could not pull image updates: '.trim($res->output),
                    ]);
                }
            } catch (SshException $e) {
                throw ValidationException::withMessages(['runtime' => $e->getMessage()]);
            }

            $audit->record('app.images_updated', $app);
            Inertia::flash('toast', ['type' => 'success', 'message' => "Pulled latest container images and updated {$app->name}."]);

            return back();
        }

        $queueDeployment->handle($app, 'manual', $request->user());
        Inertia::flash('toast', ['type' => 'success', 'message' => "Queued update deployment for {$app->name}."]);

        return back();
    }

    /** Re-renders a marketplace app's compose from its template and redeploys (ReapplyTemplate). */
    public function reapplyTemplate(Request $request, Application $app, ReapplyTemplate $reapply): RedirectResponse
    {
        Gate::authorize('deploy', $app);

        $app->loadMissing('templateInstall.template');
        $reapply->handle($app, $request->user());
        Inertia::flash('toast', ['type' => 'success', 'message' => "Re-applying the template to {$app->name}. Data and settings are kept."]);

        return back();
    }

    /**
     * Auto-provisions a MySQL or PostgreSQL database + user on the app's server and injects DB_* into .env.
     */
    public function autoDatabase(Request $request, Application $app, AppDatabaseProvisioner $provisioner): RedirectResponse
    {
        Gate::authorize('update', $app);

        if ($app->server->status !== ServerStatus::Ready) {
            throw ValidationException::withMessages(['runtime' => "Server {$app->server->name} must be ready first."]);
        }

        if ($app->isTemplate()) {
            $app->loadMissing('templateInstall.template');
            if ($app->templateInstall !== null) {
                /** @var array<string, string> $values */
                $values = $app->production()->variables()->pluck('value', 'key')->all();
                $provisioner->syncTemplateDatabaseEnv($app, $app->templateInstall->template, $values);
                Inertia::flash('toast', ['type' => 'success', 'message' => "Synced {$app->name} database credentials into Environment."]);

                return back();
            }
        }

        $data = $request->validate([
            'engine' => ['sometimes', Rule::enum(DatabaseEngine::class)],
        ]);
        $engine = DatabaseEngine::from($data['engine'] ?? 'mysql');
        $result = $provisioner->createAndAttach($app, $app->effectiveType() ?? $app->type, $engine, $request->user());

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Created {$result['engine']} database '{$result['database']}' ({$result['username']}) and updated Environment. Deploy to apply.",
        ]);

        return back();
    }

    /**
     * Enable or disable Laravel Queue, Horizon, or Reverb for a Laravel app.
     */
    public function toggleLaravelService(Request $request, Application $app, LaravelAppSetup $setup): RedirectResponse
    {
        Gate::authorize('update', $app);

        $data = $request->validate([
            'service' => ['required', 'string', Rule::in(['queue', 'horizon', 'reverb'])],
            'enabled' => ['required', 'boolean'],
        ]);

        $message = $setup->toggleService($app, $data['service'], (bool) $data['enabled'], $request->user());
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }

    /**
     * Whether Queue, Horizon and Reverb actually run on the server, checked over SSH; the panel
     * shows "Active" only on this answer, not on the stored setting.
     */
    public function laravelServiceStatus(Application $app, LaravelServiceStatus $status): JsonResponse
    {
        Gate::authorize('view', $app);

        return response()->json(['services' => $status->check($app), 'plugins' => $status->plugins($app)]);
    }

    /**
     * A dashboard's (Horizon or Pulse) password, fetched only when someone asks to reveal or copy it.
     */
    public function dashboardCredentials(Application $app, string $dashboard, AuditLogger $audit): JsonResponse
    {
        Gate::authorize('update', $app);

        $password = AppDashboards::password($app, $dashboard);
        if (! AppDashboards::enabled($app, $dashboard) || $password === null) {
            $label = AppDashboards::label($dashboard);

            return response()->json(['error' => "{$label} has no password yet. Enable {$label} first."], 404);
        }

        $audit->record("app.{$dashboard}_password_revealed", $app);

        return response()->json([
            'username' => AppDashboards::username($app, $dashboard),
            'password' => $password,
        ]);
    }

    /**
     * Replace a dashboard's password; on a live app the gate and nginx site are updated right away.
     */
    public function regenerateDashboardPassword(Request $request, Application $app, string $dashboard, LaravelAppSetup $setup): RedirectResponse
    {
        Gate::authorize('update', $app);

        $message = $setup->regenerateDashboardPassword($app, $dashboard, $request->user());
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }

    /**
     * Install a Composer plugin (e.g. Telescope, Pulse, Sanctum, Octane) for a Laravel app.
     */
    public function installLaravelPlugin(Request $request, Application $app, LaravelAppSetup $setup): RedirectResponse
    {
        Gate::authorize('update', $app);

        $data = $request->validate([
            'package' => ['required', 'string', 'max:120', 'regex:'.LaravelAppSetup::PACKAGE_REGEX],
        ], [
            'package.regex' => 'Enter a valid Composer package like laravel/telescope.',
        ]);

        $message = $setup->installPlugin($app, $data['package'], $request->user());
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }

    /**
     * Clone a site (files + .env + configuration) to the current server or another ready server with zero downtime.
     */
    public function cloneSite(Request $request, Application $app, CloneApplication $cloneApplication): RedirectResponse
    {
        Gate::authorize('view', $app);
        Gate::authorize('create', Application::class);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:50', 'regex:/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/'],
            'server' => ['required', 'string', 'size:26'],
            'domain' => ['nullable', 'string', 'max:253'],
        ], [
            'name.regex' => 'Use lowercase letters, numbers and dashes, like shop-staging.',
        ]);

        /** @var User $user */
        $user = $request->user();
        $team = Team::query()->findOrFail($app->team_id);

        $cloned = $cloneApplication->handle($team, $user, $app, $data);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Cloning {$app->name} to {$cloned->name} with zero downtime. You'll be notified once it completes.",
        ]);

        return to_route('apps.show', $cloned);
    }

    private function dockerDirSnippet(Application $app, string $quotedProject): string
    {
        $live = app(ReleaseHistory::class)->live($app);
        $livePath = ($live !== null ? $live->release_path : null) ?? ($app->path().'/current');
        $quotedLive = Shell::quote($livePath);

        return "dir={$quotedLive}; if [ ! -d \"\$dir\" ]; then dir=\$(docker ps -a --filter label=com.docker.compose.project={$quotedProject} --format '{{.Label \"com.docker.compose.project.working_dir\"}}' | head -n1); fi; cd \"\$dir\"";
    }

    private function usesDocker(Application $app): bool
    {
        return $app->isTemplate() || ($app->effectiveType() ?? $app->type) === AppType::Docker;
    }
}
