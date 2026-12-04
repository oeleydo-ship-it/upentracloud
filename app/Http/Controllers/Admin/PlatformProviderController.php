<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Jobs\SyncProviderCatalog;
use App\Domains\Providers\Models\ProviderRegion;
use App\Domains\Providers\Models\ProviderSize;
use App\Domains\Providers\Repositories\ProviderAccountRepository;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Teams\ProviderAccountController;
use App\Http\Requests\Providers\StoreProviderAccountRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Platform provider accounts used for managed servers. Super admins only (route middleware). */
class PlatformProviderController extends Controller
{
    public function __construct(private readonly ProviderAccountRepository $accounts) {}

    public function index(PlatformSettings $settings): Response
    {
        $catalog = array_map(function (ProviderType $type): array {
            $lastSync = ProviderSize::query()->where('provider_type', $type)->max('updated_at');

            return [
                'type' => $type->value,
                'label' => $type->label(),
                'regions' => ProviderRegion::query()->where('provider_type', $type)->where('available', true)->count(),
                'sizes' => ProviderSize::query()->where('provider_type', $type)->where('available', true)->count(),
                'lastSyncedAt' => $lastSync !== null ? (string) $lastSync : null,
            ];
        }, ProviderType::available());

        return Inertia::render('admin/providers', [
            'accounts' => ProviderAccountController::present($this->accounts->platform()->all()),
            'types' => ProviderAccountController::types(),
            'defaults' => [
                'provider' => $settings->get(PlatformSettingKey::DefaultManagedProvider),
                'region' => $settings->get(PlatformSettingKey::DefaultManagedRegion),
            ],
            'catalog' => $catalog,
            'regions' => ProviderRegion::query()
                ->where('available', true)
                ->orderBy('provider_type')
                ->orderBy('name')
                ->get()
                ->map(fn (ProviderRegion $r): array => [
                    'providerType' => $r->provider_type->value,
                    'slug' => $r->slug,
                    'name' => $r->name,
                ])
                ->values()
                ->all(),
            'managedEnabled' => $settings->serverModes()['managed'],
            'manualSizes' => ProviderSizeController::present(),
        ]);
    }

    public function updateDefaults(Request $request, PlatformSettings $settings): RedirectResponse
    {
        $data = $request->validate([
            'default_provider' => ['nullable', Rule::enum(ProviderType::class)],
            'default_region' => ['nullable', 'string', 'max:100'],
        ]);

        /** @var User $user */
        $user = $request->user();

        $provider = $data['default_provider'] ?: null;
        $region = $provider !== null && ! empty($data['default_region']) ? $data['default_region'] : null;

        $settings->set(PlatformSettingKey::DefaultManagedProvider, $provider, $user);
        $settings->set(PlatformSettingKey::DefaultManagedRegion, $region, $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Platform provider defaults saved.']);

        return back();
    }

    public function store(StoreProviderAccountRequest $request): RedirectResponse
    {
        $account = $this->accounts->createPlatform(
            $request->providerType(),
            $request->string('name')->trim()->toString(),
            $request->credentials(),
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
