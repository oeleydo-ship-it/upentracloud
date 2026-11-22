<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Jobs\SyncProviderCatalog;
use App\Domains\Providers\Repositories\ProviderAccountRepository;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Teams\ProviderAccountController;
use App\Http\Requests\Providers\StoreProviderAccountRequest;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/** Platform provider accounts used for managed servers. Super admins only (route middleware). */
class PlatformProviderController extends Controller
{
    public function __construct(private readonly ProviderAccountRepository $accounts) {}

    public function index(): Response
    {
        return Inertia::render('admin/providers', [
            'accounts' => ProviderAccountController::present($this->accounts->platform()->all()),
            'types' => ProviderAccountController::types(),
        ]);
    }

    public function store(StoreProviderAccountRequest $request): RedirectResponse
    {
        $account = $this->accounts->createPlatform(
            $request->providerType(),
            $request->string('name')->trim()->toString(),
            $request->string('token')->trim()->toString(),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$account->name} connected for managed servers."]);

        return back();
    }

    public function destroy(string $account): RedirectResponse
    {
        $model = $this->accounts->findPlatform($account) ?? abort(404);
        $this->accounts->delete($model);

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$model->name} removed."]);

        return back();
    }

    public function sync(): RedirectResponse
    {
        foreach (ProviderType::available() as $type) {
            SyncProviderCatalog::dispatch($type);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Catalog refresh started.']);

        return back();
    }
}
