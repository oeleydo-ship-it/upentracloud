<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domains\Platform\Install\InstallState;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends every web request to the first-run wizard until Upentra is installed, and
 * closes the wizard (404) for good afterwards. Runs before the session starts, so it
 * works before Redis or the database are reachable.
 */
class EnsureInstalled
{
    public function __construct(private readonly InstallState $state) {}

    public function handle(Request $request, Closure $next): Response
    {
        $installerRoute = $request->is('install') || $request->is('install/*');

        if ($this->state->isInstalled()) {
            abort_if($installerRoute, 404);

            return $next($request);
        }

        if ($installerRoute || $request->is('up')) {
            return $next($request);
        }

        if ($request->header('X-Inertia') !== null) {
            return response('', 409, ['X-Inertia-Location' => url('/install')]);
        }

        return redirect('/install');
    }
}
