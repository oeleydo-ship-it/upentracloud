<?php

declare(strict_types=1);

namespace App\Domains\SourceControl\Services;

use App\Domains\SourceControl\Exceptions\SourceControlException;
use App\Domains\SourceControl\Models\SourceControlAccount;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;

/** Finds a user's GitHub connection and builds a client for it. */
final class GitHubAccounts
{
    public function for(User $user): ?SourceControlAccount
    {
        return SourceControlAccount::query()->where('user_id', $user->id)->where('provider', 'github')->first();
    }

    /** @throws SourceControlException when the stored token can't be read (e.g. APP_KEY changed) */
    public function client(SourceControlAccount $account): GitHubClient
    {
        $token = $this->token($account);

        if ($token === null) {
            throw SourceControlException::reconnect("Upentra can't read its saved GitHub connection any more. Reconnect GitHub to continue.");
        }

        return new GitHubClient($token);
    }

    /** The stored OAuth token, or null when it can't be decrypted. */
    public function token(SourceControlAccount $account): ?string
    {
        try {
            return $account->token;
        } catch (DecryptException) { // @phpstan-ignore catch.neverThrown (the 'encrypted' cast throws it)
            return null;
        }
    }
}
