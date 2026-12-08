<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\BuildBoost\Models\BuildMachine;
use App\Http\Controllers\Controller;
use Inertia\Inertia;
use Inertia\Response;

/** Build machines running now and those from the last 24 hours, with the reaped count. */
class BuildMachineController extends Controller
{
    public function index(): Response
    {
        $since = now()->subDay();
        $machines = fn () => BuildMachine::withoutTeamScope()->with(['team:id,name', 'deployment.application:id,name,ulid'])->latest('id');

        return Inertia::render('admin/build-machines', [
            'live' => $machines()->live()->get()->map($this->row(...))->values()->all(),
            'recent' => $machines()->where('status', 'destroyed')->where('created_at', '>=', $since)->limit(200)->get()->map($this->row(...))->values()->all(),
            'reapedLastDay' => BuildMachine::withoutTeamScope()->where('reaped', true)->where('created_at', '>=', $since)->count(),
        ]);
    }

    /** @return array<string, mixed> */
    private function row(BuildMachine $machine): array
    {
        $app = $machine->deployment?->application;

        return [
            'ulid' => $machine->ulid,
            'team' => $machine->team?->name,
            'app' => $app?->name,
            'appUlid' => $app?->ulid,
            'size' => $machine->size->label(),
            'provider' => $machine->provider_type->label(),
            'region' => $machine->region,
            'status' => $machine->status->value,
            'outcome' => $machine->outcome?->value,
            'minutes' => $machine->minutesUsed(),
            'reaped' => $machine->reaped,
            'createdAt' => $machine->created_at->toIso8601String(),
        ];
    }
}
