<?php

declare(strict_types=1);

namespace App\Domains\Providers\Jobs;

use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Providers\OAuth\DigitalOceanOAuth;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Daily: renews OAuth access tokens before they expire, so an account nobody used for a
 * month still works. Accounts are also refreshed on use (ProviderManager::for).
 */
final class RefreshProviderTokens
{
    public function handle(DigitalOceanOAuth $oauth): void
    {
        ProviderAccount::query()->where('type', ProviderType::DigitalOcean)->each(function (ProviderAccount $account) use ($oauth): void {
            try {
                $oauth->refreshIfNeeded($account);
            } catch (Throwable $e) {
                Log::warning('Could not refresh a provider OAuth token.', ['account' => $account->ulid, 'error' => $e->getMessage()]);
            }
        });
    }
}
