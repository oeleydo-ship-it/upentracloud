<?php

declare(strict_types=1);

namespace App\Domains\Providers\Repositories;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Jobs\SyncProviderCatalog;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Providers\ProviderManager;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The only way to reach provider accounts. Team accounts are always filtered by
 * team; platform accounts (team_id null) only through the platform methods.
 */
final class ProviderAccountRepository
{
    public function __construct(
        private readonly ProviderManager $providers,
        private readonly AuditLogger $audit,
    ) {}

    /** @return Collection<int, ProviderAccount> */
    public function forTeam(Team $team): Collection
    {
        return ProviderAccount::query()->where('team_id', $team->id)->orderBy('name')->get();
    }

    public function findForTeam(Team $team, string $ulid): ?ProviderAccount
    {
        return ProviderAccount::query()->where('team_id', $team->id)->where('ulid', $ulid)->first();
    }

    /** @return Collection<int, ProviderAccount> */
    public function platform(): Collection
    {
        return ProviderAccount::query()->whereNull('team_id')->orderBy('name')->get();
    }

    public function findPlatform(string $ulid): ?ProviderAccount
    {
        return ProviderAccount::query()->whereNull('team_id')->where('ulid', $ulid)->first();
    }

    public function platformFor(ProviderType $type): ?ProviderAccount
    {
        return ProviderAccount::query()->whereNull('team_id')->where('type', $type)->oldest('id')->first();
    }

    /** Any account that can read this provider's public catalog, platform accounts first. */
    public function anyFor(ProviderType $type): ?ProviderAccount
    {
        return ProviderAccount::query()->where('type', $type)->orderByRaw('team_id is not null')->oldest('id')->first();
    }

    /**
     * @throws ValidationException (key "token") when the provider rejects the token
     */
    public function createForTeam(Team $team, ProviderType $type, string $name, string $token): ProviderAccount
    {
        return $this->create($team, $type, $name, $token);
    }

    /**
     * @throws ValidationException (key "token") when the provider rejects the token
     */
    public function createPlatform(ProviderType $type, string $name, string $token): ProviderAccount
    {
        return $this->create(null, $type, $name, $token);
    }

    /**
     * @throws ValidationException (key "account") while servers still use the account
     */
    public function delete(ProviderAccount $account): void
    {
        $inUse = Server::withoutTeamScope()->where('provider_account_id', $account->id)->exists();

        if ($inUse) {
            throw ValidationException::withMessages(['account' => 'Delete or move the servers using this account first.']);
        }

        $account->delete();
        $this->audit->record('provider_account.deleted', $account, ['type' => $account->type->value, 'name' => $account->name], $account->team);
    }

    private function create(?Team $team, ProviderType $type, string $name, string $token): ProviderAccount
    {
        try {
            $valid = $this->providers->forType($type, ['token' => $token])->validateCredentials();
        } catch (Throwable) {
            throw ValidationException::withMessages(['token' => "Couldn't reach {$type->label()} to check the token. Try again."]);
        }

        if (! $valid) {
            throw ValidationException::withMessages(['token' => "That token was rejected by {$type->label()}."]);
        }

        $isFirstOfType = ! ProviderAccount::query()->where('type', $type)->exists();

        $account = ProviderAccount::query()->create([
            'team_id' => $team?->id,
            'type' => $type,
            'name' => $name,
            'credentials' => ['token' => $token],
            'last_validated_at' => now(),
        ]);

        $this->audit->record('provider_account.created', $account, ['type' => $type->value, 'name' => $name], $team);

        if ($isFirstOfType) {
            SyncProviderCatalog::dispatch($type);
        }

        return $account;
    }
}
