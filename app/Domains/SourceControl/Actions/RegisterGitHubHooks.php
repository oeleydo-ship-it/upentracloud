<?php

declare(strict_types=1);

namespace App\Domains\SourceControl\Actions;

use App\Domains\Applications\Models\Application;
use App\Domains\SourceControl\Exceptions\SourceControlException;
use App\Domains\SourceControl\Services\GitHubAccounts;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Runs inside CreateApplication's transaction for GitHub repositories: adds the app's
 * read-only deploy key and a push webhook. GitHub changes aren't rolled back by the
 * database, so a half-done setup is undone here before the error is raised.
 */
final class RegisterGitHubHooks
{
    public function __construct(private readonly GitHubAccounts $accounts) {}

    /** @throws ValidationException */
    public function __invoke(Application $app, User $by): void
    {
        $fullName = $app->repository_full_name;

        if ($fullName === null) {
            return;
        }

        $account = $this->accounts->for($by)
            ?? throw ValidationException::withMessages(['repository_full_name' => 'Connect GitHub to use this repository.']);
        $github = $this->accounts->client($account);
        $keyId = null;

        try {
            $keyId = $github->addDeployKey($fullName, "Upentra: {$app->name}", $app->deploy_key_public);
            $hookId = $github->createPushWebhook($fullName, url("/webhooks/github/{$app->ulid}"), $app->webhook_secret);
        } catch (SourceControlException $e) {
            if ($keyId !== null) {
                rescue(fn () => $github->removeDeployKey($fullName, $keyId), report: false);
            }

            throw ValidationException::withMessages(['repository_full_name' => $e->getMessage()]);
        }

        $app->forceFill(['github_deploy_key_id' => $keyId, 'github_hook_id' => $hookId])->save();
    }
}
