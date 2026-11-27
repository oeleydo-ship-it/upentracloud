<?php

declare(strict_types=1);

namespace App\Domains\SourceControl\Services;

use App\Domains\SourceControl\Contracts\SourceControlProvider;
use App\Domains\SourceControl\Exceptions\SourceControlException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Thin Bitbucket Cloud REST API v2 client implementing SourceControlProvider.
 */
final class BitbucketClient implements SourceControlProvider
{
    private const BASE = 'https://api.bitbucket.org/2.0';

    public function __construct(private readonly string $token) {}

    public function repositories(): array
    {
        try {
            $response = Http::withToken($this->token)
                ->acceptJson()
                ->timeout(10)
                ->get(self::BASE.'/repositories', ['role' => 'member', 'pagelen' => 100]);
        } catch (ConnectionException $e) {
            throw new SourceControlException('Could not reach Bitbucket.', previous: $e);
        }

        if (! $response->successful()) {
            throw new SourceControlException("Bitbucket API error ({$response->status()}).");
        }

        /** @var list<array{full_name: string, is_private?: bool, mainbranch?: array{name?: string}}> $values */
        $values = $response->json('values') ?? [];

        return array_map(fn (array $r): array => [
            'fullName' => $r['full_name'],
            'private' => (bool) ($r['is_private'] ?? true),
            'defaultBranch' => $r['mainbranch']['name'] ?? 'main',
        ], $values);
    }

    public function branches(string $fullName): array
    {
        try {
            $response = Http::withToken($this->token)
                ->acceptJson()
                ->timeout(10)
                ->get(self::BASE."/repositories/{$fullName}/refs/branches", ['pagelen' => 100]);
        } catch (ConnectionException $e) {
            throw new SourceControlException('Could not reach Bitbucket.', previous: $e);
        }

        if (! $response->successful()) {
            throw new SourceControlException("Bitbucket API error ({$response->status()}).");
        }

        /** @var list<array{name: string}> $values */
        $values = $response->json('values') ?? [];

        return array_column($values, 'name');
    }
}
