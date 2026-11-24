<?php

declare(strict_types=1);

namespace App\Domains\Platform\Health\Checks;

use App\Domains\Platform\Health\CheckResult;
use App\Domains\Platform\Health\HealthCheck;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;

final class HorizonCheck implements HealthCheck
{
    public function __construct(private readonly MasterSupervisorRepository $masters) {}

    public function name(): string
    {
        return 'Horizon';
    }

    public function run(): CheckResult
    {
        $masters = $this->masters->all();

        if ($masters === []) {
            return CheckResult::down("Horizon isn't running");
        }

        foreach ($masters as $master) {
            if (($master->status ?? null) === 'paused') {
                return CheckResult::warning('Horizon is paused');
            }
        }

        return CheckResult::ok(count($masters) === 1 ? '1 supervisor' : count($masters).' supervisors');
    }
}
