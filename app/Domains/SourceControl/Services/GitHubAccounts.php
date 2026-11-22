<?php

declare(strict_types=1);

namespace App\Domains\SourceControl\Services;

use App\Domains\SourceControl\Models\SourceControlAccount;
use App\Models\User;

/** Finds a user's GitHub connection and builds a client for it. */
final class GitHubAccounts
{
    public function for(User $user): ?SourceControlAccount
    {
        return SourceControlAccount::query()->where('user_id', $user->id)->where('provider', 'github')->first();
    }

    public function client(SourceControlAccount $account): GitHubClient
    {
        return new GitHubClient($account->token);
    }
}
