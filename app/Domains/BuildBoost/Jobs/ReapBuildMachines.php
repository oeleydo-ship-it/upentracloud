<?php

declare(strict_types=1);

namespace App\Domains\BuildBoost\Jobs;

use App\Domains\BuildBoost\Enums\BuildMachineOutcome;
use App\Domains\BuildBoost\Models\BuildMachine;
use App\Domains\BuildBoost\Services\ArtifactStore;
use App\Domains\BuildBoost\Services\BoostEligibility;
use App\Domains\BuildBoost\Services\BuildBoostBilling;
use App\Domains\BuildBoost\Services\BuildMachines;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Exceptions\ProviderServerNotFound;
use App\Domains\Providers\ProviderManager;
use App\Domains\Providers\Repositories\ProviderAccountRepository;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Every five minutes: deletes build machines the deploy that started them didn't (a worker
 * killed mid-build, a crash), and labelled provider servers with no row at all. Reaped
 * machines are never billed. A failed delete is retried on the next run.
 */
final class ReapBuildMachines
{
    /** A live machine older than this outlived any deploy (the 45-minute build cap plus slack). */
    public const STALE_MINUTES = 50;

    /** A labelled provider server with no live row is deleted once it's this old. */
    public const ORPHAN_MINUTES = 60;

    public function handle(
        BuildMachines $machines,
        BuildBoostBilling $billing,
        ArtifactStore $artifacts,
        BoostEligibility $eligibility,
        ProviderAccountRepository $accounts,
        ProviderManager $providers,
    ): void {
        BuildMachine::withoutTeamScope()->live()->with('deployment')->lazyById()
            ->filter(fn (BuildMachine $machine) => $machine->created_at->lt(now()->subMinutes(self::STALE_MINUTES))
                || $machine->deployment === null
                || $machine->deployment->status->isFinished())
            ->each(function (BuildMachine $machine) use ($machines, $billing, $artifacts): void {
                try {
                    $machines->destroy($machine);
                } catch (Throwable $e) {
                    report($e);

                    return;
                }

                $machine->forceFill([
                    'reaped' => true,
                    'outcome' => $machine->outcome ?? BuildMachineOutcome::Reaped,
                ])->save();
                Log::warning('Reaped a leftover build machine.', ['machine' => $machine->ulid, 'deployment' => $machine->deployment_id]);

                if ($machine->artifact_key !== null) {
                    rescue(fn () => $artifacts->delete((string) $machine->artifact_key));
                }
                rescue(fn () => $billing->record($machine));
            });

        foreach ($this->providerTypes($eligibility) as $type) {
            $account = $accounts->platformFor($type);
            if ($account === null) {
                continue;
            }

            try {
                $provider = $providers->for($account);
                $servers = $provider->listByLabel('upentra', 'build-boost');
            } catch (Throwable $e) {
                report($e);

                continue;
            }

            foreach ($servers as $server) {
                $ulid = str_starts_with((string) $server->name, 'upentra-build-') ? substr((string) $server->name, 14) : null;
                $tracked = $ulid !== null && BuildMachine::withoutTeamScope()->live()->where('ulid', $ulid)->exists();
                if ($tracked || $server->createdAt === null || $server->createdAt->gt(now()->subMinutes(self::ORPHAN_MINUTES))) {
                    continue;
                }

                try {
                    $provider->deleteServer($server->id);
                } catch (ProviderServerNotFound) {
                    continue;
                } catch (Throwable $e) {
                    report($e);

                    continue;
                }
                Log::warning('Deleted a build machine server with no record.', ['provider' => $type->value, 'server' => $server->id, 'name' => $server->name]);
            }
        }
    }

    /**
     * The provider boost uses now, plus any it used in the last two days.
     *
     * @return list<ProviderType>
     */
    private function providerTypes(BoostEligibility $eligibility): array
    {
        $types = [];
        foreach (BuildMachine::withoutTeamScope()->where('created_at', '>=', now()->subDays(2))->get(['provider_type']) as $machine) {
            $types[$machine->provider_type->value] = $machine->provider_type;
        }
        $current = $eligibility->provider();
        if ($current !== null) {
            $types[$current->value] = $current;
        }

        return array_values($types);
    }
}
