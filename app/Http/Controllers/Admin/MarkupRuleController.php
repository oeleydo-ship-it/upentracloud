<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Billing\Models\MarkupRule;
use App\Domains\Billing\Services\ServerPricing;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Providers\Models\ProviderSize;
use App\Http\Controllers\Controller;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Markup on managed servers, with a preview of provider cost → customer price per size. */
class MarkupRuleController extends Controller
{
    public function index(ServerPricing $pricing, PlatformSettings $settings): Response
    {
        $rules = MarkupRule::query()
            ->orderByRaw("case scope when 'global' then 1 when 'provider' then 2 else 3 end")
            ->orderBy('provider_type')
            ->orderBy('size_slug')
            ->get();
        $sizes = ProviderSize::query()->where('available', true)->orderBy('provider_type')->orderBy('price_monthly')->get();
        $lastSync = ProviderSize::query()->max('updated_at');

        return Inertia::render('admin/markup', [
            'rules' => $rules->map(fn (MarkupRule $r) => [
                'ulid' => $r->ulid, 'scope' => $r->scope, 'providerType' => $r->provider_type, 'sizeSlug' => $r->size_slug,
                'type' => $r->type, 'value' => $r->value, 'label' => self::label($r),
            ])->values()->all(),
            'preview' => $sizes->map(function (ProviderSize $size) use ($pricing) {
                try {
                    $quote = $pricing->quote($size);
                    $rule = self::label($pricing->rule($size));
                    $margin = ServerPricing::margin($size->price_monthly, $quote['monthly']);
                } catch (ValidationException) {
                    $quote = null;
                    $rule = null;
                    $margin = null;
                }

                return [
                    'provider' => $size->provider_type->label(),
                    'size' => $size->name,
                    'cost' => $size->price_monthly,
                    'rule' => $rule,
                    'price' => $quote['monthly'] ?? null,
                    'hourly' => $quote['hourly'] ?? null,
                    'margin' => $margin['amount'] ?? null,
                    'marginPercent' => $margin['percent'] ?? null,
                ];
            })->values()->all(),
            'providers' => array_map(fn (ProviderType $t) => ['value' => $t->value, 'label' => $t->label()], ProviderType::cases()),
            'sizes' => $sizes->map(fn (ProviderSize $s) => ['providerType' => $s->provider_type->value, 'slug' => $s->slug, 'name' => $s->name])->values()->all(),
            'managedEnabled' => $settings->serverModes()['managed'],
            'platformProvidersCount' => ProviderAccount::query()->whereNull('team_id')->count(),
            'lastCatalogSync' => $lastSync !== null ? (string) $lastSync : null,
        ]);
    }

    public function store(Request $request, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'scope' => ['required', Rule::in(MarkupRule::SCOPES)],
            'provider_type' => ['required_unless:scope,global', 'nullable', Rule::enum(ProviderType::class)],
            'size_slug' => ['required_if:scope,provider_size', 'nullable', 'string', 'max:100'],
            'type' => ['required', Rule::in(MarkupRule::TYPES)],
            'value' => ['required', 'decimal:0,2', 'min:0', 'max:100000'],
        ]);

        try {
            $rule = MarkupRule::query()->create([
                'scope' => $data['scope'],
                'provider_type' => $data['scope'] === 'global' ? null : $data['provider_type'],
                'size_slug' => $data['scope'] === 'provider_size' ? $data['size_slug'] : null,
                'type' => $data['type'],
                'value' => $data['value'],
            ]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['scope' => 'There is already a rule for this scope. Edit that one instead.']);
        }

        // MySQL treats NULLs as distinct in unique keys, so check global and provider rules too.
        $duplicates = MarkupRule::query()->where('scope', $rule->scope)->where('provider_type', $rule->provider_type)
            ->where('size_slug', $rule->size_slug)->whereKeyNot($rule->id)->exists();

        if ($duplicates) {
            $rule->delete();

            throw ValidationException::withMessages(['scope' => 'There is already a rule for this scope. Edit that one instead.']);
        }

        $audit->recordPlatform('billing.markup_created', $rule, ['scope' => $rule->scope, 'type' => $rule->type, 'value' => $rule->value]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Markup rule added.']);

        return back();
    }

    public function update(Request $request, MarkupRule $rule, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(MarkupRule::TYPES)],
            'value' => ['required', 'decimal:0,2', 'min:0', 'max:100000'],
        ]);

        $rule->fill($data)->save();
        $audit->recordPlatform('billing.markup_changed', $rule, $rule->getChanges());
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Markup rule saved. Existing servers keep their price.']);

        return back();
    }

    public function destroy(MarkupRule $rule, AuditLogger $audit): RedirectResponse
    {
        $rule->delete();
        $audit->recordPlatform('billing.markup_deleted', $rule, ['scope' => $rule->scope]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Markup rule removed.']);

        return back();
    }

    private static function label(MarkupRule $rule): string
    {
        $where = match ($rule->scope) {
            'global' => 'Everything',
            'provider' => ProviderType::from((string) $rule->provider_type)->label(),
            default => ProviderType::from((string) $rule->provider_type)->label().' '.self::sizeName($rule),
        };
        $what = $rule->type === 'percent' ? "+{$rule->value}%" : '+$'.$rule->value;

        return "{$where}: {$what}";
    }

    private static function sizeName(MarkupRule $rule): string
    {
        return (string) (ProviderSize::query()->where('provider_type', $rule->provider_type)->where('slug', $rule->size_slug)->value('name') ?? $rule->size_slug);
    }
}
