<?php

declare(strict_types=1);

namespace App\Domains\BuildBoost\Services;

use App\Domains\Applications\Services\EnvRenderer;
use App\Domains\Backups\Exceptions\StorageException;
use App\Domains\BuildBoost\Contracts\BuildMachineShell;
use App\Domains\BuildBoost\Enums\BoostSize;
use App\Domains\BuildBoost\Enums\BuildMachineOutcome;
use App\Domains\BuildBoost\Exceptions\BuildMachineLost;
use App\Domains\BuildBoost\Models\BuildMachine;
use App\Domains\Deployments\Exceptions\DeploymentCancelled;
use App\Domains\Deployments\Exceptions\DeploymentFailed;
use App\Domains\Deployments\Pipeline\DeploymentContext;
use App\Domains\Deployments\Support\GitCredentials;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Ssh\Data\CommandResult;
use Throwable;

/**
 * Install and Build of a boosted deployment: on a temporary build machine instead of the
 * customer's server. The server keeps its clone (detection, .env, database); the built
 * release replaces it through the platform bucket. finish() always deletes the machine.
 */
final class BoostedBuild
{
    /** Where the release is built on the machine; the env file sits where install-node links it from. */
    private const ROOT = '/root/build';

    private const RELEASE = '/root/build/app';

    public const NEEDS_DATABASE = "This build connects to your server's database, which the build machine can't reach. Move migrations and seeds to Post-deploy commands, or turn Build boost off for this app.";

    /** In a failure reason, marks a boosted step killed for memory (the retry button looks for it). */
    public const OUT_OF_MEMORY = 'build machine ran out of memory during this step';

    public const TIMED_OUT = 'The build took more than 45 minutes on the boost machine.';

    public const TRANSFER_FAILED = "Couldn't move the build to your server. Nothing was charged. Deploy again.";

    /** A refused connection to a database or Redis on the server's localhost, as Node and Prisma report it. */
    private const DATABASE_PATTERN = '/ECONNREFUSED (127\.0\.0\.1|::1|localhost):(3306|5432|6379|27017)|\bP1001\b|Can\'t reach database server at `?(localhost|127\.0\.0\.1)/i';

    public function __construct(
        private readonly BuildMachines $machines,
        private readonly BoostEligibility $eligibility,
        private readonly BuildMachineShell $shell,
        private readonly ArtifactStore $artifacts,
        private readonly ScriptRenderer $scripts,
        private readonly EnvRenderer $env,
    ) {}

    public function applies(DeploymentContext $context): bool
    {
        return $context->boost !== null && ! $context->isRollback() && $context->type->usesNode();
    }

    /** @throws DeploymentFailed */
    public function install(DeploymentContext $context): void
    {
        /** @var BoostSize $size */
        $size = $context->boost;
        $reason = $this->eligibility->reason($context->app, $size, $context->type);
        if ($reason !== null) {
            throw new DeploymentFailed($reason);
        }

        $machine = $this->machines->acquire($context, $size);
        $context->buildMachine = $machine;
        $this->stopIfCancelled($context);

        $this->onMachine($context, function () use ($context, $machine): void {
            $this->shell->upload($machine, $this->env->formats($context->app)['node'], self::ROOT.'/shared/.env.node');
            $this->shell->upload($machine, (string) $context->app->deploy_key_private, self::ROOT.'/.deploy_key');
        });

        $this->runOnMachine($context, 'build-machine.prepare', [
            'repositoryUrl' => $context->app->repository_url,
            'branch' => $context->deployment->branch,
            'commitSha' => $context->deployment->commit_sha,
            ...GitCredentials::scriptData($context->app),
            'pin' => $this->packageManagerPin($context),
        ], "Couldn't clone {$context->deployment->branch} on the build machine. Nothing was charged. Deploy again.", BuildMachineOutcome::SetupFailed);
        $this->stopIfCancelled($context);

        $this->runOnMachine($context, 'deploy.install-node', $this->nodeData($context), "{$context->packageManager} install failed. See the Installing output.");
    }

    /** @throws DeploymentFailed */
    public function build(DeploymentContext $context): void
    {
        $machine = $context->buildMachine ?? throw new DeploymentFailed(BuildMachineLost::MESSAGE);

        $this->runOnMachine($context, 'deploy.build-node', $this->nodeData($context), 'The build failed. See the Building output.');

        $key = $this->artifacts->keyFor($machine);
        $machine->forceFill(['artifact_key' => $key])->save();

        try {
            $putUrl = $this->artifacts->putUrl($key);
        } catch (StorageException $e) {
            report($e);
            $this->transferFailed($machine);
        }

        // Packing counts against the machine's time cap like the build itself.
        $pack = $this->machineResult($context, 'build-machine.pack', ['putUrl' => $putUrl], min(900, $this->secondsLeft($machine)));
        $sha = DeploymentContext::marker($pack->output, 'sha256');
        if (! $pack->successful() || $sha === null || preg_match('/^[0-9a-f]{64}$/', $sha) !== 1) {
            $this->transferFailed($machine);
        }

        // The build is in the bucket: the machine's work is done, so it stops costing anything now
        // rather than idling through the download, activation and health check.
        $machine->forceFill(['outcome' => BuildMachineOutcome::Succeeded])->save();
        try {
            $this->machines->destroy($machine);
            $context->output("Build machine: deleted.\n");
        } catch (Throwable $e) {
            report($e); // finish() and the reaper try again.
        }

        // Signed only now, so a slow pack and upload can't use up its lifetime.
        try {
            $getUrl = $this->artifacts->getUrl($key);
        } catch (StorageException $e) {
            report($e);
            $this->transferFailed($machine);
        }

        $context->output("Moving the build to {$context->server->name}...\n");
        $unpack = $context->attempt('deploy.unpack-boost', [
            'release' => $context->releasePath,
            'appPath' => $context->app->path(),
            'getUrl' => $getUrl,
            'sha256' => $sha,
        ], timeout: 900);

        if (! $unpack->successful()) {
            $this->transferFailed($machine);
        }
    }

    /**
     * Always called once the stages are over, whatever happened: settles the outcome, deletes
     * the machine and the archive, and records the minutes. Never throws.
     */
    public function finish(DeploymentContext $context, ?Throwable $error): void
    {
        $machine = $context->buildMachine;
        if ($machine === null) {
            return;
        }

        if ($machine->outcome === null) {
            $machine->forceFill(['outcome' => $error instanceof DeploymentCancelled ? BuildMachineOutcome::Cancelled : BuildMachineOutcome::MachineLost])->save();
        }

        try {
            $this->machines->destroy($machine);
        } catch (Throwable $e) {
            report($e); // The reaper deletes it.
        }

        if ($machine->artifact_key !== null) {
            try {
                $this->artifacts->delete($machine->artifact_key);
            } catch (Throwable $e) {
                report($e); // The bucket's lifecycle rule removes it within a day.
            }
        }

        $this->bill($machine);
    }

    /** Records the machine's minutes; wired to billing in BuildBoostBilling. */
    private function bill(BuildMachine $machine): void
    {
        try {
            app(BuildBoostBilling::class)->record($machine);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Run a script on the machine, streaming into the stage; a failure becomes the deploy's reason.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws DeploymentFailed
     */
    private function runOnMachine(DeploymentContext $context, string $script, array $data, string $failure, BuildMachineOutcome $failedAs = BuildMachineOutcome::BuildFailed): void
    {
        /** @var BuildMachine $machine */
        $machine = $context->buildMachine;
        $result = $this->machineResult($context, $script, $data, $this->secondsLeft($machine));

        if ($result->timedOut) {
            $machine->forceFill(['outcome' => BuildMachineOutcome::TimedOut])->save();

            throw new DeploymentFailed(self::TIMED_OUT);
        }

        if ($result->successful()) {
            return;
        }

        $machine->forceFill(['outcome' => $failedAs])->save();
        if ($failedAs !== BuildMachineOutcome::BuildFailed) {
            throw new DeploymentFailed($failure);
        }

        if (preg_match(self::DATABASE_PATTERN, $result->output) === 1) {
            throw new DeploymentFailed(self::NEEDS_DATABASE);
        }

        if (DeploymentContext::killedForMemory($result)) {
            $advice = $machine->size->bigger() === null
                ? "Even {$machine->size->label()} wasn't enough. Try a Build command that builds one package at a time."
                : "Try Build boost {$machine->size->bigger()->label()}.";

            throw new DeploymentFailed(trim("{$failure} The {$machine->size->label()} ".self::OUT_OF_MEMORY." (the process was killed). {$advice}"));
        }

        throw new DeploymentFailed($failure);
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws DeploymentFailed when the machine is lost
     */
    private function machineResult(DeploymentContext $context, string $script, array $data, int $timeout): CommandResult
    {
        /** @var BuildMachine $machine */
        $machine = $context->buildMachine;

        return $this->onMachine($context, fn () => $this->shell->runScript($machine, $this->scripts->render($script, $data), $context->output(...), max(60, $timeout)));
    }

    /**
     * @template T
     *
     * @param  callable(): T  $call
     * @return T
     *
     * @throws DeploymentFailed
     */
    private function onMachine(DeploymentContext $context, callable $call): mixed
    {
        try {
            return $call();
        } catch (BuildMachineLost $e) {
            $context->buildMachine?->forceFill(['outcome' => BuildMachineOutcome::MachineLost])->save();

            throw new DeploymentFailed(BuildMachineLost::MESSAGE, previous: $e);
        }
    }

    /** A cancel requested while the machine was being set up stops the deploy before the next step. */
    private function stopIfCancelled(DeploymentContext $context): void
    {
        if (BuildMachines::cancelRequested($context)) {
            throw new DeploymentCancelled;
        }
    }

    private function transferFailed(BuildMachine $machine): never
    {
        $machine->forceFill(['outcome' => BuildMachineOutcome::TransferFailed])->save();

        throw new DeploymentFailed(self::TRANSFER_FAILED);
    }

    /** @return array<string, mixed> */
    private function nodeData(DeploymentContext $context): array
    {
        return [
            'appPath' => self::ROOT,
            'release' => self::RELEASE,
            'packageManager' => $context->packageManager,
            'nodeMajor' => $context->nodeMajor,
            'buildCommand' => $context->app->build_command,
        ];
    }

    /** The server's version of the app's package manager, when package.json doesn't name one. */
    private function packageManagerPin(DeploymentContext $context): ?string
    {
        if (isset($context->package['packageManager'])) {
            return null;
        }

        $version = $context->packageManagerVersions[$context->packageManager] ?? null;

        return $version !== null && in_array($context->packageManager, ['pnpm', 'yarn', 'bun'], true) ? "{$context->packageManager}@{$version}" : null;
    }

    /** Machine time left under the 45-minute cap. */
    private function secondsLeft(BuildMachine $machine): int
    {
        return BuildMachine::MAX_MINUTES * 60 - (int) $machine->created_at->diffInSeconds(now(), absolute: true);
    }
}
