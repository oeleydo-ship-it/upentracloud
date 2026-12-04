<?php

declare(strict_types=1);

namespace App\Domains\Providers\Jobs;

use App\Domains\Providers\Data\ProviderRegion as RegionData;
use App\Domains\Providers\Data\ProviderSize as SizeData;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Models\ProviderRegion;
use App\Domains\Providers\Models\ProviderSize;
use App\Domains\Providers\ProviderManager;
use App\Domains\Providers\Repositories\ProviderAccountRepository;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/**
 * Pulls regions, sizes and provider cost into the local catalog (used by the
 * create-server form and cost snapshots). Entries the provider no longer lists
 * are kept but marked unavailable so existing servers still resolve. For providers without
 * a size API (Contabo) only regions are synced; super admins manage the sizes.
 */
final class SyncProviderCatalog implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public readonly ProviderType $type) {}

    public function uniqueId(): string
    {
        return $this->type->value;
    }

    public function handle(ProviderManager $providers): void
    {
        $account = app(ProviderAccountRepository::class)->anyFor($this->type);

        if ($account === null) {
            return;
        }

        $provider = $providers->for($account);
        $regions = $provider->listRegions();
        $sizes = $provider->listSizes();

        DB::transaction(function () use ($regions, $sizes): void {
            ProviderRegion::query()->where('provider_type', $this->type)->update(['available' => false]);
            // Sizes entered by a super admin (providers without a catalog API) are left alone.
            if ($this->type->listsSizes()) {
                ProviderSize::query()->where('provider_type', $this->type)->update(['available' => false]);
            }

            $regions->each(fn (RegionData $r) => ProviderRegion::query()->updateOrCreate(
                ['provider_type' => $this->type, 'slug' => $r->slug],
                ['name' => $r->name, 'available' => $r->available],
            ));

            $sizes->each(fn (SizeData $s) => ProviderSize::query()->updateOrCreate(
                ['provider_type' => $this->type, 'slug' => $s->slug],
                [
                    'name' => $s->name,
                    'cpus' => $s->cpus,
                    'memory_mb' => $s->memoryMb,
                    'disk_gb' => $s->diskGb,
                    'price_hourly' => $s->priceHourly,
                    'price_monthly' => $s->priceMonthly,
                    'currency' => $s->currency,
                    'regions' => $s->regions,
                    'available' => $s->available,
                ],
            ));
        });
    }
}
