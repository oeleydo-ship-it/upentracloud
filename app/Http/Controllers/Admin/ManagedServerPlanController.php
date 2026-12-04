<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Billing\Models\ManagedServerPlan;
use App\Domains\Billing\Services\ServerPricing;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Models\ProviderSize;
use App\Domains\Servers\Models\Server;
use App\Http\Controllers\Controller;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Managed server plans: the provider sizes sold as managed servers, each at a fixed monthly
 * price with its own recurring Stripe price. Servers keep the price they were bought at.
 */
class ManagedServerPlanController extends Controller
{
    /**
     * For the admin plans page: every plan, and every available size with its provider cost
     * and the price the markup rules would suggest.
     *
     * @return array{plans: list<array<string, mixed>>, sizes: list<array<string, mixed>>}
     */
    public static function props(): array
    {
        $pricing = app(ServerPricing::class);
        $sizes = ProviderSize::query()->where('available', true)->orderBy('provider_type')->orderBy('price_monthly')->get();
        $costs = $sizes->keyBy(fn (ProviderSize $s) => $s->provider_type->value.'/'.$s->slug);

        return [
            'plans' => ManagedServerPlan::query()->orderBy('sort')->orderBy('price_monthly')->get()->map(function (ManagedServerPlan $p) use ($costs): array {
                $size = $costs->get($p->provider_type->value.'/'.$p->size_slug);

                return [
                    'ulid' => $p->ulid, 'name' => $p->name, 'providerType' => $p->provider_type->value,
                    'providerLabel' => $p->provider_type->label(), 'sizeSlug' => $p->size_slug, 'sizeName' => $size?->name,
                    'cost' => $size?->price_monthly, 'priceMonthly' => $p->price_monthly, 'stripePriceId' => $p->stripe_price_id,
                    'margin' => $size === null ? null : ServerPricing::margin($size->price_monthly, $p->price_monthly),
                    'isActive' => $p->is_active, 'available' => $p->purchasable(), 'sort' => $p->sort,
                    'servers' => Server::withoutTeamScope()->where('managed_plan_id', $p->id)->count(),
                ];
            })->values()->all(),
            'sizes' => $sizes->map(fn (ProviderSize $s) => [
                'providerType' => $s->provider_type->value, 'providerLabel' => $s->provider_type->label(),
                'slug' => $s->slug, 'name' => $s->name, 'cpus' => $s->cpus, 'memoryMb' => $s->memory_mb, 'diskGb' => $s->disk_gb,
                'cost' => $s->price_monthly, 'suggestedPrice' => $pricing->monthlyOrNull($s),
            ])->values()->all(),
        ];
    }

    public function store(Request $request, AuditLogger $audit): RedirectResponse
    {
        $data = $this->validated($request, true);

        try {
            $plan = ManagedServerPlan::query()->create($data);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['size_slug' => 'That size already has a managed plan.']);
        }

        $audit->recordPlatform('billing.managed_plan_created', $plan, $data);
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$plan->name} added."]);

        return back();
    }

    public function update(Request $request, ManagedServerPlan $managedPlan, AuditLogger $audit): RedirectResponse
    {
        $managedPlan->fill($this->validated($request, false))->save();

        $audit->recordPlatform('billing.managed_plan_edited', $managedPlan, $managedPlan->getChanges());
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$managedPlan->name} saved."]);

        return back();
    }

    public function destroy(ManagedServerPlan $managedPlan, AuditLogger $audit): RedirectResponse
    {
        if (Server::withoutTeamScope()->withTrashed()->where('managed_plan_id', $managedPlan->id)->exists()) {
            throw ValidationException::withMessages(['plan' => "Servers were bought on {$managedPlan->name}, so it can't be deleted. Turn it off to stop selling it."]);
        }

        $managedPlan->delete();
        $audit->recordPlatform('billing.managed_plan_deleted', $managedPlan, ['name' => $managedPlan->name]);
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$managedPlan->name} deleted."]);

        return back();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $creating): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:50'],
            'provider_type' => [Rule::requiredIf($creating), Rule::enum(ProviderType::class)],
            'size_slug' => [Rule::requiredIf($creating), 'string', 'max:100'],
            'price_monthly' => ['required', 'decimal:0,2', 'min:0.5', 'max:100000'],
            'stripe_price_id' => ['nullable', 'string', 'regex:/^price_[A-Za-z0-9_]{1,90}$/'],
            'is_active' => ['required', 'boolean'],
            'sort' => ['sometimes', 'integer', 'min:0', 'max:10000'],
        ], ['stripe_price_id.regex' => 'Use a Stripe price ID, like price_1Abc….']);

        if ($creating && ProviderSize::query()->where('provider_type', $data['provider_type'])->where('slug', $data['size_slug'])->doesntExist()) {
            throw ValidationException::withMessages(['size_slug' => 'Choose one of the provider sizes.']);
        }

        // The provider and size of a plan stay as they are: servers were bought on them.
        return $creating ? $data : collect($data)->except(['provider_type', 'size_slug'])->all();
    }
}
