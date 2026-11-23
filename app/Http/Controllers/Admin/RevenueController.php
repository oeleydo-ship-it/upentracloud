<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Billing\Services\Revenue;
use App\Http\Controllers\Controller;
use Inertia\Inertia;
use Inertia\Response;

class RevenueController extends Controller
{
    public function __invoke(Revenue $revenue): Response
    {
        return Inertia::render('admin/revenue', [
            'month' => now()->format('F Y'),
            'revenue' => $revenue->thisMonth(),
        ]);
    }
}
