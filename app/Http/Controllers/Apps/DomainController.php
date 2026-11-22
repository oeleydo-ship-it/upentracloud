<?php

declare(strict_types=1);

namespace App\Http\Controllers\Apps;

use App\Domains\Applications\Models\Application;
use App\Domains\Domains\Actions\AddDomain;
use App\Domains\Domains\Actions\RemoveDomain;
use App\Domains\Domains\Actions\VerifyDomain;
use App\Domains\Domains\Models\Domain;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class DomainController extends Controller
{
    public function store(Request $request, Application $app, AddDomain $addDomain): RedirectResponse
    {
        Gate::authorize('manageDomains', $app);
        $validated = $request->validate(['hostname' => ['required', 'string', 'max:260']]);

        $domain = $addDomain->handle($app, $validated['hostname']);
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$domain->hostname} added. Point its A record at the server, then verify."]);

        return back();
    }

    public function verify(Application $app, Domain $domain, VerifyDomain $verifyDomain): RedirectResponse
    {
        Gate::authorize('manageDomains', $app);

        $verifyDomain->handle($domain);
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$domain->hostname} is verified."]);

        return back();
    }

    public function destroy(Application $app, Domain $domain, RemoveDomain $removeDomain): RedirectResponse
    {
        Gate::authorize('manageDomains', $app);

        $removeDomain->handle($domain);
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$domain->hostname} removed."]);

        return back();
    }
}
