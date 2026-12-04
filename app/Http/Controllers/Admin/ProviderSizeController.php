<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Models\ProviderRegion;
use App\Domains\Providers\Models\ProviderSize;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Sizes for providers whose API has no product catalog (Contabo): a super admin enters
 * each product's ID, specs and monthly cost. Super admins only (route middleware).
 * Hiding a size keeps the row, so servers and managed plans that use it still resolve.
 */
class ProviderSizeController extends Controller
{
    /** Hours in a month, to derive the hourly cost shown next to hourly providers. */
    private const HOURS_PER_MONTH = 730;

    /**
     * @return list<array<string, mixed>>
     */
    public static function present(): array
    {
        $types = array_values(array_filter(ProviderType::available(), fn (ProviderType $t) => ! $t->listsSizes()));

        return array_map(fn (ProviderType $type): array => [
            'type' => $type->value,
            'label' => $type->label(),
            'regions' => ProviderRegion::query()->where('provider_type', $type)->where('available', true)->orderBy('name')->get()
                ->map(fn (ProviderRegion $r) => ['slug' => $r->slug, 'name' => $r->name])->values()->all(),
            'sizes' => ProviderSize::query()->where('provider_type', $type)->orderBy('price_monthly')->get()
                ->map(fn (ProviderSize $s) => [
                    'id' => $s->id,
                    'slug' => $s->slug,
                    'name' => $s->name,
                    'cpus' => $s->cpus,
                    'memoryGb' => round($s->memory_mb / 1024, 1),
                    'diskGb' => $s->disk_gb,
                    'priceMonthly' => $s->price_monthly,
                    'currency' => $s->currency,
                    'regions' => $s->regions,
                    'available' => $s->available,
                ])->values()->all(),
        ], $types);
    }

    public function store(Request $request, AuditLogger $audit): RedirectResponse
    {
        $manual = array_map(fn (ProviderType $t) => $t->value, array_filter(ProviderType::available(), fn (ProviderType $t) => ! $t->listsSizes()));

        $data = $request->validate([
            'provider_type' => ['required', Rule::in($manual)],
            'slug' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9_-]+$/'],
            'name' => ['required', 'string', 'max:80'],
            'cpus' => ['required', 'integer', 'min:1', 'max:512'],
            'memory_gb' => ['required', 'numeric', 'min:0.5', 'max:4096'],
            'disk_gb' => ['required', 'integer', 'min:1', 'max:100000'],
            'price_monthly' => ['required', 'numeric', 'min:0', 'max:100000'],
            'currency' => ['required', Rule::in(['EUR', 'USD'])],
            'regions' => ['required', 'array', 'min:1'],
            'regions.*' => ['string', 'max:50'],
        ]);

        $type = ProviderType::from($data['provider_type']);
        $known = ProviderRegion::query()->where('provider_type', $type)->pluck('slug')->all();
        $regions = array_values(array_unique(array_filter($data['regions'], fn (string $r) => in_array($r, $known, true))));

        if ($regions === []) {
            return back()->withErrors(['regions' => 'Pick at least one region. Refresh the catalog if none are listed.']);
        }

        $monthly = number_format((float) $data['price_monthly'], 2, '.', '');

        $size = ProviderSize::query()->updateOrCreate(
            ['provider_type' => $type, 'slug' => $data['slug']],
            [
                'name' => $data['name'],
                'cpus' => (int) $data['cpus'],
                'memory_mb' => (int) round((float) $data['memory_gb'] * 1024),
                'disk_gb' => (int) $data['disk_gb'],
                'price_monthly' => $monthly,
                'price_hourly' => number_format((float) $monthly / self::HOURS_PER_MONTH, 5, '.', ''),
                'currency' => $data['currency'],
                'regions' => $regions,
                'available' => true,
            ],
        );

        $audit->recordPlatform('provider_size.saved', $size, ['type' => $type->value, 'slug' => $size->slug, 'price_monthly' => $monthly]);
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$type->label()} product {$size->slug} saved."]);

        return back();
    }

    /** Stops offering the size on the create page. */
    public function hide(ProviderSize $size, AuditLogger $audit): RedirectResponse
    {
        abort_if($size->provider_type->listsSizes(), 404);

        $size->forceFill(['available' => false])->save();
        $audit->recordPlatform('provider_size.hidden', $size, ['type' => $size->provider_type->value, 'slug' => $size->slug]);
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$size->slug} is no longer offered."]);

        return back();
    }
}
