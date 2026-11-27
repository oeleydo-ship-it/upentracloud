<?php

declare(strict_types=1);

namespace App\Domains\Billing\Services;

use App\Domains\Billing\Models\MarkupRule;
use App\Domains\Providers\Models\ProviderSize;
use Illuminate\Validation\ValidationException;

/**
 * The customer price of a managed server: provider monthly cost plus the most specific
 * markup rule, rounded up to the cent; the hourly price is that ÷ 730 hours, rounded up
 * to five decimals. Without a global rule managed servers aren't sold at all, so nothing
 * is ever sold at cost by accident.
 */
final class ServerPricing
{
    public const HOURS_PER_MONTH = 730;

    /**
     * @return array{hourly: string, monthly: string}
     *
     * @throws ValidationException
     */
    public function quote(ProviderSize $size): array
    {
        $rule = $this->rule($size);
        $cost = (float) $size->price_monthly;
        $monthly = $rule->type === 'percent'
            ? $cost * (1 + (float) $rule->value / 100)
            : $cost + (float) $rule->value;

        $monthly = self::ceil($monthly, 2);

        return [
            'hourly' => number_format(self::ceil($monthly / self::HOURS_PER_MONTH, 5), 5, '.', ''),
            'monthly' => number_format($monthly, 2, '.', ''),
        ];
    }

    /** @throws ValidationException */
    public function rule(ProviderSize $size): MarkupRule
    {
        $type = $size->provider_type->value;

        return MarkupRule::query()->where('scope', 'provider_size')->where('provider_type', $type)->where('size_slug', $size->slug)->first()
            ?? MarkupRule::query()->where('scope', 'provider')->where('provider_type', $type)->first()
            ?? MarkupRule::query()->where('scope', 'global')->first()
            ?? throw ValidationException::withMessages(['size' => "Managed servers aren't priced yet."]);
    }

    /** The customer price, or null when managed servers aren't priced yet. */
    public function monthlyOrNull(ProviderSize $size): ?string
    {
        try {
            return $this->quote($size)['monthly'];
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * Compute monthly margin amount and percentage from provider cost and customer price.
     *
     * @return array{amount: string, percent: string}
     */
    public static function margin(string|float $cost, string|float $price): array
    {
        $costVal = (float) $cost;
        $priceVal = (float) $price;
        $amount = $priceVal - $costVal;
        $percent = $costVal > 0 ? ($amount / $costVal) * 100 : 0.0;

        return [
            'amount' => number_format($amount, 2, '.', ''),
            'percent' => number_format($percent, 1, '.', ''),
        ];
    }

    /** Rounds up, ignoring float noise below a millionth of the last place. */
    private static function ceil(float $value, int $places): float
    {
        $factor = 10 ** $places;

        return ceil(round($value * $factor, 6)) / $factor;
    }
}
