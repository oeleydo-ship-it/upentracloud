<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Platform\Health\SystemHealth;
use App\Http\Controllers\Controller;
use Inertia\Inertia;
use Inertia\Response;

class HealthController extends Controller
{
    public function __invoke(SystemHealth $health): Response
    {
        return Inertia::render('admin/health', [
            'report' => $health->report(),
            'checkedAt' => now()->toIso8601String(),
        ]);
    }
}
