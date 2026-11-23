<?php

declare(strict_types=1);

namespace App\Http\Controllers\Servers;

use App\Domains\Monitoring\Services\MetricSeries;
use App\Domains\Servers\Models\Server;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class MetricsController extends Controller
{
    public function __invoke(Request $request, Server $server): JsonResponse
    {
        Gate::authorize('view', $server);
        $range = (string) $request->validate(['range' => ['required', Rule::in(MetricSeries::RANGES)]])['range'];

        return response()->json(['range' => $range, 'points' => MetricSeries::for($server, $range)]);
    }
}
