<?php

declare(strict_types=1);

namespace App\Domains\SourceControl\Services;

use App\Domains\SourceControl\Contracts\SourceControlProvider;
use App\Domains\SourceControl\Exceptions\SourceControlException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Thin GitLab REST API v4 client implementing SourceControlProvider.
 */
final class GitLabClient implements SourceControlProvider
{
    private const BASE = 'https://gitlab.com/api/v4';

    public function __construct(private readonly string $token) {}

    public function repositories(): array
    {
        try {
            $response = Http::withToken($this->token)
                ->acceptJson()
                ->timeout(10)
                ->get(self::BASE.'/projects', [
                    'membership' => 'true',
                    'simple' => 'true',
                    'per_page' => 100,
                    'order_by' => 'last_activity_at',
                ]);
        } catch (ConnectionException $e) {
            throw new SourceControlException('Could not reach GitLab.', previous: $e);
        }

        if (! $response->successful()) {
            throw new SourceControlException("GitLab API error ({$response->status()}).");
        }

        /** @var list<array{path_with_namespace: string, visibility?: string, default_branch?: string}> $projects */
        $projects = $response->json() ?? [];

        return array_map(fn (array $p): array => [
            'fullName' => $p['path_with_namespace'],
            'private' => ($p['visibility'] ?? 'private') !== 'public',
            'defaultBranch' => $p['default_branch'] ?? 'main',
        ], $projects);
    }

    public function branches(string $fullName): array
    {
        try {
            $encoded = rawurlencode($fullName);
            $response = Http::withToken($this->token)
                ->acceptJson()
                ->timeout(10)
                ->get(self::BASE."/projects/{$encoded}/repository/branches", ['per_page' => 100]);
        } catch (ConnectionException $e) {
            throw new SourceControlException('Could not reach GitLab.', previous: $e);
        }

        if (! $response->successful()) {
            throw new SourceControlException("GitLab API error ({$response->status()}).");
        }

        /** @var list<array{name: string}> $branches */
        $branches = $response->json() ?? [];

        return array_column($branches, 'name');
    }
}
