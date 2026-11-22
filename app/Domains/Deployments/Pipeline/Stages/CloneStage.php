<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Pipeline\Stages;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Exceptions\DetectionFailed;
use App\Domains\Applications\Services\ProjectDetector;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Exceptions\DeploymentFailed;
use App\Domains\Deployments\Pipeline\DeploymentContext;
use App\Domains\Deployments\Pipeline\PipelineStage;
use Illuminate\Support\Str;

/** Clones the branch (or the requested commit) into a new release, then works out the app type. */
final class CloneStage implements PipelineStage
{
    public function __construct(private readonly ProjectDetector $detector) {}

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
            $context->output("Using {$install->template->name} {$install->template_version} from the marketplace.
");
            $context->run('deploy.write-compose', [
                'release' => $context->releasePath,
                'appPath' => $app->path(),
                'compose' => $install->compose,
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
        ], failure: "Couldn't clone {$context->deployment->branch}. Check the repository address, the branch and that the deploy key is added to the repository.", timeout: 600);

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

        if ($app->type === AppType::Auto) {
            try {
                $context->type = $this->detector->detect($files, $context->package);
            } catch (DetectionFailed $e) {
                throw new DeploymentFailed($e->getMessage(), previous: $e);
            }

            $context->output("Detected a {$context->type->label()} app.\n");
        }

        $app->forceFill(['detected_type' => $context->type->value])->save();

        // Remember where a React build lands, so later nginx refreshes serve the right folder.
        if ($context->type === AppType::React && $app->web_directory === null) {
            $app->forceFill(['web_directory' => $this->detector->buildDirectory($context->package ?? [])])->save();
        }
    }
}
