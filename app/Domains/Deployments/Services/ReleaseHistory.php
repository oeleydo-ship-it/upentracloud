<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Services;

use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;

/**
 * Which releases are still on the server: those of the last few successful deploys.
 * A rollback reuses an older release folder, so releases are counted by path.
 */
final class ReleaseHistory
{
    /** @return list<string> release paths, newest first */
    public function kept(Application $app): array
    {
        $paths = [];

        $completed = Deployment::withoutTeamScope()
            ->where('application_id', $app->id)
            ->where('status', DeploymentStatus::Completed)
            ->whereNotNull('release_path')
            ->latest('id')
            ->limit(50)
            ->pluck('release_path');

        foreach ($completed as $path) {
            if (! in_array($path, $paths, true)) {
                $paths[] = (string) $path;
            }

            if (count($paths) === (int) config('deployments.keep_releases')) {
                break;
            }
        }

        return $paths;
    }

    public function live(Application $app): ?Deployment
    {
        return Deployment::withoutTeamScope()
            ->where('application_id', $app->id)
            ->where('status', DeploymentStatus::Completed)
            ->latest('id')
            ->first();
    }
}
