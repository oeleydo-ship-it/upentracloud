<?php

declare(strict_types=1);

namespace App\Domains\SourceControl\Services;

use App\Domains\SourceControl\Exceptions\SourceControlException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Thin GitHub REST client acting as one user (OAuth token). Every failure becomes a
 * SourceControlException whose message can be shown to the customer.
 */
final class GitHubClient
{
    private const BASE = 'https://api.github.com';

    private const MAX_REPOSITORIES = 300;

    public function __construct(private readonly string $token) {}

    /**
     * Repositories the user can push to, most recently updated first.
     *
     * @return list<array{fullName: string, private: bool, defaultBranch: string}>
     */
    public function repositories(): array
    {
        $repositories = [];

        for ($page = 1; count($repositories) < self::MAX_REPOSITORIES; $page++) {
            /** @var list<array{full_name: string, private: bool, default_branch: string}> $batch */
            $batch = $this->send('repository', fn (PendingRequest $http) => $http->get('/user/repos', [
                'per_page' => 100, 'page' => $page, 'sort' => 'updated', 'affiliation' => 'owner,collaborator,organization_member',
            ]))->json();

            foreach ($batch as $repo) {
                $repositories[] = ['fullName' => $repo['full_name'], 'private' => (bool) $repo['private'], 'defaultBranch' => $repo['default_branch']];
            }

            if (count($batch) < 100) {
                break;
            }
        }

        return array_slice($repositories, 0, self::MAX_REPOSITORIES);
    }

    /** @return list<string> */
    public function branches(string $fullName): array
    {
        /** @var list<array{name: string}> $branches */
        $branches = $this->send($fullName, fn (PendingRequest $http) => $http->get("/repos/{$fullName}/branches", ['per_page' => 100]))->json();

        return array_column($branches, 'name');
    }

    public function addDeployKey(string $fullName, string $title, string $publicKey): int
    {
        return (int) $this->send($fullName, fn (PendingRequest $http) => $http->post("/repos/{$fullName}/keys", [
            'title' => $title, 'key' => $publicKey, 'read_only' => true,
        ]))->json('id');
    }

    public function removeDeployKey(string $fullName, int $id): void
    {
        $this->send($fullName, fn (PendingRequest $http) => $http->delete("/repos/{$fullName}/keys/{$id}"), ignoreMissing: true);
    }

    public function createPushWebhook(string $fullName, string $url, string $secret): int
    {
        return (int) $this->send($fullName, fn (PendingRequest $http) => $http->post("/repos/{$fullName}/hooks", [
            'name' => 'web',
            'active' => true,
            'events' => ['push'],
            'config' => ['url' => $url, 'content_type' => 'json', 'secret' => $secret, 'insecure_ssl' => '0'],
        ]))->json('id');
    }

    public function deleteWebhook(string $fullName, int $id): void
    {
        $this->send($fullName, fn (PendingRequest $http) => $http->delete("/repos/{$fullName}/hooks/{$id}"), ignoreMissing: true);
    }

    /** @return array{sha: string, message: string} */
    public function latestCommit(string $fullName, string $branch): array
    {
        $commit = $this->send($fullName, fn (PendingRequest $http) => $http->get("/repos/{$fullName}/commits/".rawurlencode($branch)));

        return [
            'sha' => (string) $commit->json('sha'),
            'message' => strtok((string) $commit->json('commit.message'), "\n") ?: '',
        ];
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     *
     * @throws SourceControlException
     */
    private function send(string $subject, callable $call, bool $ignoreMissing = false): Response
    {
        $http = Http::baseUrl(self::BASE)
            ->withToken($this->token)
            ->withHeaders(['X-GitHub-Api-Version' => '2022-11-28'])
            ->accept('application/vnd.github+json')
            ->timeout(15)
            ->connectTimeout(5);

        try {
            $response = $call($http);
        } catch (ConnectionException $e) {
            Log::warning('GitHub API unreachable.', ['subject' => $subject, 'error' => $e->getMessage()]);

            throw new SourceControlException("Couldn't reach GitHub. Try again in a minute.");
        }

        if ($response->successful() || ($ignoreMissing && $response->notFound())) {
            return $response;
        }

        if ($response->status() === 401) {
            throw SourceControlException::reconnect('GitHub no longer accepts this connection (it was revoked or expired). Reconnect GitHub to continue.');
        }

        // Keep the real cause for operators; the customer sees the short message below.
        Log::warning('GitHub API call failed.', ['status' => $response->status(), 'subject' => $subject]);

        throw new SourceControlException(match (true) {
            $response->notFound(), $response->forbidden() => "GitHub can't find {$subject}, or your connection can't manage it.",
            $response->status() === 422 => 'GitHub refused the change: '.((string) ($response->json('errors.0.message') ?? $response->json('message') ?? 'invalid request')).'.',
            $response->status() === 429 => 'GitHub is rate limiting requests. Try again in a few minutes.',
            default => 'GitHub returned an error. Try again in a minute.',
        });
    }
}
