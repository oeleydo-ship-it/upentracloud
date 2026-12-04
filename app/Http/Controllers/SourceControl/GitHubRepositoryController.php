<?php

declare(strict_types=1);

namespace App\Http\Controllers\SourceControl;

use App\Domains\SourceControl\Exceptions\SourceControlException;
use App\Domains\SourceControl\Services\GitHubAccounts;
use App\Domains\SourceControl\Services\GitHubClient;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** JSON for the create-app form's repository and branch pickers. */
class GitHubRepositoryController extends Controller
{
    public function __construct(private readonly GitHubAccounts $accounts) {}

    public function index(Request $request): JsonResponse
    {
        return $this->withClient($request, fn (GitHubClient $github) => ['repositories' => $github->repositories()]);
    }

    public function branches(Request $request, string $owner, string $repo): JsonResponse
    {
        return $this->withClient($request, fn (GitHubClient $github) => ['branches' => $github->branches("{$owner}/{$repo}")]);
    }

    /**
     * @param  callable(GitHubClient): array<string, mixed>  $call
     */
    private function withClient(Request $request, callable $call): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $account = $this->accounts->for($user);

        // 409 + reconnect: only connecting GitHub (again) fixes it; 502: GitHub itself failed, retrying may help.
        if ($account === null) {
            return response()->json(['message' => 'Connect GitHub first.', 'reconnect' => true], 409);
        }

        try {
            return response()->json($call($this->accounts->client($account)));
        } catch (SourceControlException $e) {
            return response()->json(['message' => $e->getMessage(), 'reconnect' => $e->reconnect], $e->reconnect ? 409 : 502);
        }
    }
}
