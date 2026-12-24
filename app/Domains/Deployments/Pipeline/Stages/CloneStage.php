<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Pipeline\Stages;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Exceptions\DetectionFailed;
use App\Domains\Applications\Services\EnvRenderer;
use App\Domains\Applications\Services\LaravelAppSetup;
use App\Domains\Applications\Services\PhpRuntimeService;
use App\Domains\Applications\Services\ProjectDetector;
use App\Domains\Databases\Enums\DatabaseEngine;
use App\Domains\Databases\Services\AppDatabaseProvisioner;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Exceptions\DeploymentFailed;
use App\Domains\Deployments\Pipeline\DeploymentContext;
use App\Domains\Deployments\Pipeline\PipelineStage;
use App\Domains\Deployments\Services\NodeVersion;
use App\Domains\Deployments\Support\GitCredentials;
use App\Domains\Deployments\Support\SecretRedactor;
use App\Domains\Servers\Services\PhpVersionManager;
use App\Domains\Ssh\Contracts\SshService;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Clones the branch (or the requested commit) into a new release, works out the app type, and auto-provisions a DB when needed. */
final class CloneStage implements PipelineStage
{
    public function __construct(
        private readonly ProjectDetector $detector,
        private readonly AppDatabaseProvisioner $dbProvisioner,
        private readonly EnvRenderer $env,
        private readonly SshService $ssh,
    ) {}

    public function name(): DeploymentStatus
    {
        return DeploymentStatus::Cloning;
    }

    public function appliesTo(AppType $type): bool
    {
        return true;
    }

    public function run(DeploymentContext $context): void
    {
        $app = $context->app;

        if ($app->isTemplate()) {
            $install = $app->templateInstall ?? throw new DeploymentFailed('This app has lost its marketplace template. Contact support.');
            $context->type = AppType::Docker;
            $context->output("Using {$install->template->name} {$install->template_version} from the marketplace.\n");
            $release = $context->deployment->template_release ?? PhpRuntimeService::releaseForTemplate($app, $install);
            if ($app->staging_for_id && $context->deployment->template_release === null) {
                $context->deployment->forceFill(['template_release' => $release])->save();
            }
            $context->run('deploy.write-compose', [
                'release' => $context->releasePath,
                'appPath' => $app->path(),
                ...$release,
            ], failure: "Couldn't write the app's compose file on the server.", timeout: 120);
            $app->forceFill(['detected_type' => AppType::Docker->value])->save();

            return;
        }

        if ($context->isRollback()) {
            $context->output("Using the release of commit {$context->deployment->commit_sha} that's still on the server.\n");
            $this->detect($context, 'That release is no longer on the server. Redeploy that commit instead.');

            return;
        }

        $clone = $context->run('deploy.clone', [
            'release' => $context->releasePath,
            'repositoryUrl' => $app->repository_url,
            'branch' => $context->deployment->branch,
            'commitSha' => $context->deployment->commit_sha,
            'keyFile' => $app->path().'/.deploy_key',
            ...GitCredentials::scriptData($app),
        ], failure: "Couldn't clone {$context->deployment->branch}. Check the repository address and the branch, and that the deploy key is added to the repository (or, for a private https address, that its access token is saved in Settings and still valid).", timeout: 600);

        $sha = DeploymentContext::marker($clone->output, 'sha');
        $message = DeploymentContext::marker($clone->output, 'message');
        $context->deployment->forceFill(array_filter([
            'commit_sha' => $sha !== null && preg_match('/^[0-9a-f]{7,64}$/', $sha) === 1 ? $sha : null,
            'commit_message' => $message !== null ? Str::limit($message, 490) : null,
        ], fn ($v) => $v !== null))->save();

        $this->detect($context, "Couldn't read the repository files.");
    }

    private function detect(DeploymentContext $context, string $failure): void
    {
        $app = $context->app;
        $detect = $context->run('deploy.detect', ['release' => $context->releasePath], failure: $failure, timeout: 120);
        $files = array_values(array_filter(explode("\n", (string) base64_decode((string) DeploymentContext::marker($detect->output, 'files'), true))));
        $packageJson = DeploymentContext::marker($detect->output, 'package');
        $package = $packageJson !== null ? json_decode((string) base64_decode($packageJson, true), true) : null;
        $context->package = is_array($package) ? $package : null;
        $context->packageManager = $this->detector->packageManager($files);
        $this->nodeVersion($context, DeploymentContext::marker($detect->output, 'nodeversion'));
        $this->serverFacts($context, $detect->output);

        $envExampleB64 = DeploymentContext::marker($detect->output, 'envexample');
        $envExample = $envExampleB64 !== null ? (string) base64_decode($envExampleB64, true) : '';

        if ($app->type === AppType::Auto) {
            try {
                $context->type = $this->detector->detect($files, $context->package);
            } catch (DetectionFailed $e) {
                throw new DeploymentFailed($e->getMessage(), previous: $e);
            }

            $context->output("Detected a {$context->type->label()} app.\n");
        }

        $app->forceFill(['detected_type' => $context->type->value])->save();

        // A chosen type the repository can't run as would only fail minutes later, in the health check.
        $mismatch = $this->detector->mismatch($context->type, $files, $context->package, $app->start_command !== null, $app->buildsWithDocker());
        if ($mismatch !== null) {
            throw new DeploymentFailed($mismatch);
        }

        // Remember where a React build lands, so later nginx refreshes serve the right folder.
        if ($context->type === AppType::React && $app->web_directory === null) {
            $app->forceFill(['web_directory' => $this->detector->buildDirectory($context->package ?? [])])->save();
        }

        if (! $context->isRollback()) {
            $envSynced = false;
            if ($context->type === AppType::Laravel && app(LaravelAppSetup::class)->ensureLaravelEnvDefaults($app)) {
                $context->useRedactor(SecretRedactor::for($app));
                $this->syncUpdatedEnv($context);
                $envSynced = true;
                $context->output("Generated APP_KEY and production defaults for Laravel .env.\n");
            }

            $provisioned = $this->provisionDatabase($context, $files, $envExample);
            if ($provisioned !== null) {
                $context->useRedactor(SecretRedactor::for($app));
                $this->syncUpdatedEnv($context);
                $context->output("Set up {$provisioned['engine']} database '{$provisioned['database']}' and user '{$provisioned['username']}', and updated .env.\n");
            } elseif (! $envSynced && $context->type === AppType::Laravel) {
                // Ensure .env on server reflects current Environment tab values.
                $this->syncUpdatedEnv($context);
            }
        }

        if ($context->type === AppType::Laravel && AppDatabaseProvisioner::usesPostgres($app)) {
            $context->run('servers.ensure-php-pgsql', ['version' => $app->phpVersion()],
                failure: "Couldn't check the PostgreSQL extension for PHP {$app->phpVersion()} on the server.",
                asRoot: true, timeout: 600, exitReasons: PhpVersionManager::pgsqlFailures($context->server, $app->phpVersion()));
        }
    }

    /**
     * A database chosen for the app must be there, or migrate would fail with a vaguer error (or
     * run on SQLite), so the deploy stops. On automatic it's a best guess and the deploy goes on.
     *
     * @param  list<string>  $files
     * @return array{database: string, username: string, engine: string}|null
     *
     * @throws DeploymentFailed
     */
    private function provisionDatabase(DeploymentContext $context, array $files, string $envExample): ?array
    {
        $app = $context->app;

        try {
            return $this->dbProvisioner->provisionForGitApp($app, $context->type, $files, $context->package, $envExample, output: $context->output(...));
        } catch (Throwable $e) {
            if ($app->database_choice === null) {
                $context->output("Note: automatic database setup skipped ({$e->getMessage()}).\n");

                return null;
            }

            $engine = DatabaseEngine::from($app->database_choice)->label();

            // Only messages written for people; anything else is ours to look into.
            if (! $e instanceof ValidationException) {
                report($e);
            }
            $why = $e instanceof ValidationException ? $e->getMessage() : "Something went wrong on Upentra's side.";

            throw new DeploymentFailed("Couldn't create the {$engine} database for {$app->name}. {$why} "
                .'Fix that and deploy again, or enter your own database in the Environment tab.', previous: $e);
        }
    }

    private function serverFacts(DeploymentContext $context, string $output): void
    {
        $facts = DeploymentContext::serverFacts($output);
        $context->serverNodeMajor = $facts['nodeMajor'];
        $context->packageManagerVersions = $facts['packageManagers'];

        $known = array_filter(['os_version' => $facts['osVersion'], 'arch' => $facts['arch']], fn (?string $v) => $v !== null);
        if ($known !== []) {
            $context->server->forceFill($known);
            if ($context->server->isDirty()) {
                $context->server->saveQuietly();
            }
        }
    }

    private function nodeVersion(DeploymentContext $context, ?string $versionFileB64): void
    {
        $versionFile = $versionFileB64 !== null ? (string) base64_decode($versionFileB64, true) : null;
        $wanted = app(NodeVersion::class)->resolve($versionFile, $context->package);

        if ($wanted === null) {
            return;
        }

        if ($wanted['major'] === null) {
            $context->output("Note: {$wanted['reason']}, which Upentra can't install, so Node ".NodeVersion::SYSTEM." is used.\n");

            return;
        }

        if ($wanted['major'] !== NodeVersion::SYSTEM) {
            $context->nodeMajor = $wanted['major'];
            $context->output("Using Node {$wanted['major']}, from {$wanted['reason']}.\n");
        }
    }

    private function syncUpdatedEnv(DeploymentContext $context): void
    {
        $uploads = '/root/.upentra/uploads/'.$context->deployment->ulid;
        $this->ssh->execute($context->server, 'install -d -m 700 /root/.upentra/uploads');

        $files = array_combine(array_values(EnvRenderer::FORMATS), array_values($this->env->formats($context->app)));
        $envUploads = [];

        foreach ($files as $name => $contents) {
            $this->ssh->upload($context->server, $contents, $uploads.$name);
            $envUploads[$name] = $uploads.$name;
        }

        $this->ssh->upload($context->server, $context->app->deploy_key_private, "{$uploads}.key");

        $context->run('deploy.prepare', [
            'appPath' => $context->app->path(),
            'envUploads' => $envUploads,
            'keyUpload' => "{$uploads}.key",
        ], failure: "Couldn't update the app's .env on the server.", asRoot: true, timeout: 120);
    }
}
