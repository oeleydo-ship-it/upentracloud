<?php

declare(strict_types=1);

namespace App\Domains\BuildBoost\Services;

use App\Domains\BuildBoost\Contracts\BuildMachineShell;
use App\Domains\BuildBoost\Enums\BoostSize;
use App\Domains\BuildBoost\Enums\BuildMachineOutcome;
use App\Domains\BuildBoost\Enums\BuildMachineStatus;
use App\Domains\BuildBoost\Models\BuildMachine;
use App\Domains\Deployments\Exceptions\DeploymentCancelled;
use App\Domains\Deployments\Exceptions\DeploymentFailed;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Deployments\Pipeline\DeploymentContext;
use App\Domains\Deployments\Services\NodeVersion;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Providers\Contracts\CloudProvider;
use App\Domains\Providers\Data\CreateServerData;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Exceptions\ProviderException;
use App\Domains\Providers\Exceptions\ProviderServerNotFound;
use App\Domains\Providers\ProviderManager;
use App\Domains\Providers\Repositories\ProviderAccountRepository;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Ssh\KeyGenerator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Starts, waits for and deletes Build boost machines on the platform's provider account.
 * Machines are counted against per-team and platform-wide limits; a deploy over a limit
 * waits (unbilled) for a slot.
 */
final class BuildMachines
{
    public const POLL_SECONDS = 10;

    /** 10 minutes of waiting for a free slot. */
    public const SLOT_POLLS = 60;

    /** 4 minutes for the machine to boot and finish cloud-init. */
    public const READY_POLLS = 24;

    public const BUSY = 'All build machines are busy. Nothing was charged. Deploy again in a few minutes.';

    public const BOOT_FAILED = "The build machine didn't start. Nothing was charged. Deploy again.";

    public function __construct(
        private readonly PlatformSettings $settings,
        private readonly BoostEligibility $eligibility,
        private readonly ProviderAccountRepository $accounts,
        private readonly ProviderManager $providers,
        private readonly BoostRegion $regions,
        private readonly BuildMachineShell $shell,
        private readonly KeyGenerator $keys,
        private readonly ScriptRenderer $scripts,
    ) {}

    /**
     * A Ready machine for this deployment.
     *
     * @throws DeploymentFailed when no slot frees up or the machine doesn't start (nothing charged)
     */
    public function acquire(DeploymentContext $context, BoostSize $size): BuildMachine
    {
        $type = $this->eligibility->provider() ?? throw new DeploymentFailed("Build boost isn't available right now.");
        $account = $this->accounts->platformFor($type) ?? throw new DeploymentFailed("Build boost isn't available right now.");
        $region = $this->regions->for($context->server, $type);
        $price = (string) $this->settings->get($size->priceSetting());

        $machine = $this->reserve($context, $type, $account->id, $region, $size, $price);

        $context->output(sprintf(
            "Starting %s %s build machine (%s, %s) at $%s per minute.\n",
            $size === BoostSize::Gb8 ? 'an' : 'a', $size->label(), $type->label(), $region, $price,
        ));

        $keys = $this->keys->ed25519("upentra-build-{$machine->ulid}");
        $machine->forceFill(['private_key' => $keys['private']])->save();
        $provider = $this->providers->for($account);

        try {
            $created = $provider->createServer(new CreateServerData(
                name: "upentra-build-{$machine->ulid}",
                region: $region,
                size: $size->providerSize($type),
                userData: $this->scripts->render('build-machine.cloud-init', [
                    'publicKey' => $keys['public'],
                    'nodeMajor' => $context->serverNodeMajor ?? NodeVersion::SYSTEM,
                ]),
                labels: ['upentra' => 'build-boost', 'upentra-build' => $machine->ulid],
                image: self::image($type, (string) $context->server->os_version),
            ));
        } catch (ProviderException $e) {
            report($e);
            $this->finishWithoutMachine($machine);

            throw new DeploymentFailed(self::BOOT_FAILED, previous: $e);
        }

        $machine->forceFill(['provider_server_id' => $created->id])->save();

        if (! $this->waitUntilReady($provider, $machine, $context)) {
            if (self::cancelRequested($context)) {
                $machine->forceFill(['outcome' => BuildMachineOutcome::CancelledEarly])->save();
                $this->destroy($machine);

                throw new DeploymentCancelled;
            }

            $machine->forceFill(['outcome' => BuildMachineOutcome::BootFailed])->save();
            $this->destroy($machine);

            throw new DeploymentFailed(self::BOOT_FAILED);
        }

        $machine->forceFill(['status' => BuildMachineStatus::Ready, 'ready_at' => now()])->save();
        $context->output("Build machine: ready.\n");

        return $machine;
    }

    /**
     * Delete the machine at the provider and close its row. Safe to call twice; a machine
     * the provider no longer has counts as deleted.
     *
     * @throws ProviderException when the provider couldn't delete it (the reaper retries)
     */
    public function destroy(BuildMachine $machine): void
    {
        if ($machine->status === BuildMachineStatus::Destroyed) {
            return;
        }

        if ($machine->provider_server_id !== null) {
            $account = $machine->providerAccount ?? $this->accounts->platformFor($machine->provider_type);

            try {
                if ($account !== null) {
                    $this->providers->for($account)->deleteServer($machine->provider_server_id);
                }
            } catch (ProviderServerNotFound) {
                // Already gone.
            }
        }

        $machine->forceFill([
            'status' => BuildMachineStatus::Destroyed,
            'destroyed_at' => $machine->destroyed_at ?? now(),
            'private_key' => null,
        ])->save();
    }

    /** The provider's Ubuntu image matching the server's release. */
    public static function image(ProviderType $type, string $osVersion): string
    {
        return match ($type) {
            ProviderType::DigitalOcean => 'ubuntu-'.str_replace('.', '-', $osVersion).'-x64',
            default => "ubuntu-{$osVersion}",
        };
    }

    /**
     * Wait (unbilled) for the team and the platform to be under their limits, then claim a
     * slot by inserting the Creating row. A lock keeps two deploys from taking the last slot.
     *
     * @throws DeploymentFailed after SLOT_POLLS
     */
    private function reserve(DeploymentContext $context, ProviderType $type, int $accountId, string $region, BoostSize $size, string $price): BuildMachine
    {
        $teamLimit = (int) $this->settings->get(PlatformSettingKey::BuildBoostTeamLimit);
        $platformLimit = (int) $this->settings->get(PlatformSettingKey::BuildBoostPlatformLimit);
        $announced = false;

        for ($poll = 0; $poll <= self::SLOT_POLLS; $poll++) {
            if (self::cancelRequested($context)) {
                throw new DeploymentCancelled;
            }

            $machine = Cache::lock('build-boost:slots', 30)->block(30, function () use ($context, $type, $accountId, $region, $size, $price, $teamLimit, $platformLimit): ?BuildMachine {
                $live = BuildMachine::withoutTeamScope()->live();
                if ((clone $live)->count() >= $platformLimit || (clone $live)->where('team_id', $context->app->team_id)->count() >= $teamLimit) {
                    return null;
                }

                return BuildMachine::withoutTeamScope()->create([
                    'team_id' => $context->app->team_id,
                    'deployment_id' => $context->deployment->id,
                    'provider_type' => $type,
                    'provider_account_id' => $accountId,
                    'region' => $region,
                    'size' => $size,
                    'status' => BuildMachineStatus::Creating,
                    'price_units_per_minute' => (int) round((float) $price * 100000),
                ]);
            });

            if ($machine !== null) {
                return $machine;
            }

            if ($poll === self::SLOT_POLLS) {
                break;
            }

            if (! $announced) {
                $context->output("Waiting for a free build machine…\n");
                $announced = true;
            }

            Sleep::for(self::POLL_SECONDS)->seconds();
        }

        throw new DeploymentFailed(self::BUSY);
    }

    private function waitUntilReady(CloudProvider $provider, BuildMachine $machine, DeploymentContext $context): bool
    {
        for ($poll = 0; $poll < self::READY_POLLS; $poll++) {
            if (self::cancelRequested($context)) {
                return false;
            }

            try {
                if ($machine->ipv4 === null) {
                    $ip = $provider->getServer((string) $machine->provider_server_id)->ipv4;
                    if ($ip !== null) {
                        $machine->forceFill(['ipv4' => $ip])->save();
                    }
                }

                if ($machine->ipv4 !== null && $this->shell->isReady($machine)) {
                    return true;
                }
            } catch (Throwable $e) {
                report($e);
            }

            Sleep::for(self::POLL_SECONDS)->seconds();
        }

        return false;
    }

    /** Whether someone asked to cancel this deploy (it stops at the next safe point). */
    public static function cancelRequested(DeploymentContext $context): bool
    {
        return Deployment::withoutTeamScope()->whereKey($context->deployment->id)->whereNotNull('cancel_requested_at')->exists();
    }

    private function finishWithoutMachine(BuildMachine $machine): void
    {
        $machine->forceFill([
            'outcome' => BuildMachineOutcome::BootFailed,
            'status' => BuildMachineStatus::Destroyed,
            'destroyed_at' => now(),
            'private_key' => null,
        ])->save();
    }
}
