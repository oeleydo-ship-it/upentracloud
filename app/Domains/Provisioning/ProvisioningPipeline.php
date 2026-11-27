<?php

declare(strict_types=1);

namespace App\Domains\Provisioning;

use App\Domains\Provisioning\Steps\CreateProviderServer;
use App\Domains\Provisioning\Steps\InstallAgent;
use App\Domains\Provisioning\Steps\MarkServerReady;
use App\Domains\Provisioning\Steps\ProvisioningStep;
use App\Domains\Provisioning\Steps\RunProvisioningScript;
use App\Domains\Provisioning\Steps\WaitForServerActive;
use App\Domains\Provisioning\Steps\WaitForSsh;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Services\PhpseclibSshService;
use Illuminate\Support\Facades\Bus;
use InvalidArgumentException;

/** Builds and dispatches the provisioning chain (spec §7). */
final class ProvisioningPipeline
{
    /** @var list<class-string<ProvisioningStep>> */
    public const STEPS = [
        CreateProviderServer::class,
        WaitForServerActive::class,
        WaitForSsh::class,
        RunProvisioningScript::class,
        InstallAgent::class,
        MarkServerReady::class,
    ];

    /** @return list<string> */
    public function stepsFor(Server $server): array
    {
        return array_map(fn (string $step) => $step::stepName(), $this->classesFor($server));
    }

    public function start(Server $server): void
    {
        $this->dispatch($server, $this->classesFor($server));
    }

    /**
     * Resume a failed server at the step that failed. Provider steps restart at
     * create (idempotent), so no second VM is made.
     */
    public function retry(Server $server): void
    {
        if ($server->status !== ServerStatus::Failed) {
            throw new InvalidArgumentException('Only a failed server can be retried.');
        }

        $names = array_map(fn (string $step) => $step::stepName(), self::STEPS);
        $index = array_search($server->failed_step, $names, true);
        $index = $index === false ? 0 : $index;

        [$from, $status] = match (true) {
            $index <= 1 => [0, ServerStatus::Creating],
            $index === 2 => [2, ServerStatus::Connecting],
            default => [$index, ServerStatus::Provisioning],
        };

        if ($server->mode === ServerMode::Byo && $from < 2) {
            [$from, $status] = [2, ServerStatus::Connecting];
        }

        $server->forceFill(['failed_step' => null, 'failure_reason' => null])->save();
        $server->transitionTo($status, 'Retrying setup');

        PhpseclibSshService::releaseScriptLock($server->id);

        $this->dispatch($server, array_slice(self::STEPS, $from));
    }

    /** @return list<class-string<ProvisioningStep>> */
    private function classesFor(Server $server): array
    {
        return $server->mode === ServerMode::Byo ? array_slice(self::STEPS, 2) : self::STEPS;
    }

    /**
     * @param  list<class-string<ProvisioningStep>>  $steps
     */
    private function dispatch(Server $server, array $steps): void
    {
        Bus::chain(array_map(fn (string $step) => new $step($server->id), $steps))
            ->onConnection((string) config('queue.long_connection'))
            ->onQueue('provisioning')
            ->dispatch();
    }
}
