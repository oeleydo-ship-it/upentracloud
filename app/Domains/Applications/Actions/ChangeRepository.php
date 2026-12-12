<?php

declare(strict_types=1);

namespace App\Domains\Applications\Actions;

use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Services\AuditLogger;
use App\Domains\SourceControl\Actions\RegisterGitHubHooks;
use App\Domains\SourceControl\Services\GitHubAccounts;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Points a Git app at another repository address, branch or access token. The next deploy
 * clones from the new values. The token is write-only: a blank one keeps the saved token.
 *
 * Apps linked to a GitHub repository (deploy key and push webhook added through the GitHub
 * connection) stay linked while the address names the same repository. Pointed at another
 * one, the old repository's deploy key and webhook are removed and, when it is a GitHub
 * repository the user's GitHub connection can reach, added to the new one; otherwise the app
 * becomes a plain Git app (deploy key and webhook added by hand, from Settings).
 * Authorization: ApplicationPolicy::update.
 */
final class ChangeRepository
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly GitHubAccounts $github,
        private readonly RegisterGitHubHooks $registerHooks,
    ) {}

    /**
     * @param  array{repository_url: string, branch: string, repository_token?: string|null, clear_token?: bool}  $input
     * @return list<string> notes for the person, e.g. that the GitHub webhook couldn't be moved
     */
    public function handle(Application $app, User $by, array $input): array
    {
        $url = trim($input['repository_url']);
        $branch = trim($input['branch']);
        $newToken = trim((string) ($input['repository_token'] ?? ''));
        $isSsh = ! str_starts_with($url, 'https://');
        $hadToken = $app->getRawOriginal('repository_token') !== null;
        $notes = [];

        if ($isSsh && $newToken !== '') {
            throw ValidationException::withMessages(['repository_token' => 'Access tokens work with https:// addresses. git@ addresses use the deploy key.']);
        }

        $tokenChange = match (true) {
            $newToken !== '' => 'replaced',
            $hadToken && ($isSsh || ($input['clear_token'] ?? false)) => 'cleared',
            default => 'unchanged',
        };

        $oldUrl = $app->repository_url;
        $oldBranch = $app->branch;
        $oldFullName = $app->repository_full_name;
        $newFullName = self::gitHubFullName($url);
        $repositoryMoved = $oldFullName !== null && strcasecmp($oldFullName, (string) $newFullName) !== 0;

        if ($repositoryMoved) {
            $this->unlinkGitHub($app, $by);
        }

        $app->forceFill([
            'repository_url' => $url,
            'branch' => $branch,
        ]);
        if ($tokenChange === 'replaced') {
            $app->forceFill(['repository_token' => $newToken]);
        } elseif ($tokenChange === 'cleared') {
            $app->forceFill(['repository_token' => null]);
        }
        if ($oldUrl !== $url || $oldBranch !== $branch) {
            // A waiting push belonged to the old repository or branch.
            $app->forceFill(['pending_commit_sha' => null, 'pending_commit_message' => null, 'pending_commit_at' => null]);
        }
        $app->save();

        if ($repositoryMoved && $newFullName !== null && $this->github->for($by) !== null) {
            $app->forceFill(['repository_full_name' => $newFullName, 'repository_provider' => 'github'])->save();
            try {
                ($this->registerHooks)($app, $by);
            } catch (ValidationException) {
                $app->forceFill(['repository_full_name' => null, 'repository_provider' => 'git', 'github_deploy_key_id' => null, 'github_hook_id' => null])->save();
                $notes[] = "Upentra couldn't add its deploy key and webhook to {$newFullName} through your GitHub connection. Add them by hand from Settings.";
            }
        } elseif ($repositoryMoved) {
            $notes[] = 'The new repository needs the deploy key (or an access token) and, for automatic deploys, the push webhook from Settings.';
        }

        $changes = array_filter([
            'repository_url' => $oldUrl !== $url ? ['from' => $oldUrl, 'to' => $url] : null,
            'branch' => $oldBranch !== $branch ? ['from' => $oldBranch, 'to' => $branch] : null,
            // Only whether it changed: the token itself never goes into the audit log.
            'access' => match ($tokenChange) {
                'replaced' => 'token replaced',
                'cleared' => 'token removed',
                default => null,
            },
            'github' => $repositoryMoved ? ['from' => $oldFullName, 'to' => $app->repository_full_name] : null,
        ]);
        if ($changes !== []) {
            $this->audit->record('app.repository_changed', $app, $changes);
        }

        return $notes;
    }

    /** owner/name for a github.com address (https or git@), else null. */
    public static function gitHubFullName(string $url): ?string
    {
        if (preg_match('#^(?:https://github\.com/|git@github\.com:)([A-Za-z0-9._-]+)/([A-Za-z0-9._-]+?)(?:\.git)?/?$#i', $url, $m) !== 1) {
            return null;
        }

        return "{$m[1]}/{$m[2]}";
    }

    /** Remove the deploy key and webhook from the repository the app no longer deploys. */
    private function unlinkGitHub(Application $app, User $by): void
    {
        $account = $this->github->for($by);
        $client = $account !== null ? rescue(fn () => $this->github->client($account), report: false) : null;

        if ($client !== null && $app->repository_full_name !== null) {
            foreach ([[$app->github_deploy_key_id, 'removeDeployKey'], [$app->github_hook_id, 'deleteWebhook']] as [$id, $method]) {
                if ($id !== null) {
                    rescue(fn () => $client->{$method}($app->repository_full_name, (int) $id), report: false);
                }
            }
        }

        $app->forceFill([
            'repository_full_name' => null,
            'repository_provider' => 'git',
            'github_deploy_key_id' => null,
            'github_hook_id' => null,
        ]);
    }
}
