import { router, useForm } from '@inertiajs/react';
import { type FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

export type ManualSize = {
    id: number;
    slug: string;
    name: string;
    cpus: number;
    memoryGb: number;
    diskGb: number;
    priceMonthly: string;
    currency: string;
    regions: string[];
    available: boolean;
};

export type ManualSizeCatalog = {
    type: string;
    label: string;
    regions: { slug: string; name: string }[];
    sizes: ManualSize[];
};

const SELECT =
    'h-9 rounded-md border border-input bg-transparent px-3 text-sm shadow-xs focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none';

/**
 * Products for a provider whose API has no product or price catalog (Contabo). A super admin
 * enters each product ID, its specs and what it costs; the create page offers these.
 */
export function ManualSizesPanel({ catalog }: { catalog: ManualSizeCatalog }) {
    const allRegions = catalog.regions.map((r) => r.slug);
    const form = useForm({
        provider_type: catalog.type,
        slug: '',
        name: '',
        cpus: '',
        memory_gb: '',
        disk_gb: '',
        price_monthly: '',
        currency: 'EUR',
        regions: allRegions,
    });

    const edit = (size: ManualSize) =>
        form.setData({
            provider_type: catalog.type,
            slug: size.slug,
            name: size.name,
            cpus: String(size.cpus),
            memory_gb: String(size.memoryGb),
            disk_gb: String(size.diskGb),
            price_monthly: size.priceMonthly,
            currency: size.currency,
            regions: size.regions,
        });

    const save = (event: FormEvent) => {
        event.preventDefault();
        form.post('/admin/providers/sizes', {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    };

    const toggleRegion = (slug: string) =>
        form.setData(
            'regions',
            form.data.regions.includes(slug)
                ? form.data.regions.filter((r) => r !== slug)
                : [...form.data.regions, slug],
        );

    const regionName = (slug: string) =>
        catalog.regions.find((r) => r.slug === slug)?.name ?? slug;

    return (
        <section
            aria-labelledby={`manual-sizes-${catalog.type}`}
            className="flex max-w-4xl flex-col gap-3"
        >
            <div>
                <h2
                    id={`manual-sizes-${catalog.type}`}
                    className="text-base font-semibold"
                >
                    {catalog.label} products
                </h2>
                <p className="mt-1 max-w-prose text-sm text-muted-foreground">
                    {catalog.label}&apos;s API lists regions but not products
                    or prices. Enter each product you want to offer, using its
                    product ID from {catalog.label} (for example V91), and what
                    it costs per month. {catalog.label} bills monthly: servers
                    are ordered for one month at a time and cancelled when
                    deleted. These products are offered for managed servers
                    and for customers&apos; own {catalog.label} accounts.
                </p>
            </div>

            {catalog.sizes.length > 0 ? (
                <table className="w-full border-y bg-card text-left text-sm">
                    <thead className="text-muted-foreground">
                        <tr className="border-b">
                            <th className="px-3 py-2 font-medium">Product</th>
                            <th className="px-3 py-2 font-medium">Specs</th>
                            <th className="px-3 py-2 font-medium">Cost / month</th>
                            <th className="px-3 py-2 font-medium">Regions</th>
                            <th className="px-3 py-2">
                                <span className="sr-only">Actions</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {catalog.sizes.map((size) => (
                            <tr
                                key={size.id}
                                className={
                                    size.available
                                        ? 'border-b last:border-0'
                                        : 'border-b text-muted-foreground last:border-0'
                                }
                            >
                                <td className="px-3 py-2.5">
                                    <div className="font-medium">
                                        {size.name}
                                    </div>
                                    <div className="font-mono text-xs text-muted-foreground">
                                        {size.slug}
                                        {size.available ? '' : ' · hidden'}
                                    </div>
                                </td>
                                <td className="px-3 py-2.5 tabular-nums">
                                    {size.cpus} vCPU · {size.memoryGb} GB ·{' '}
                                    {size.diskGb} GB disk
                                </td>
                                <td className="px-3 py-2.5 tabular-nums">
                                    {size.priceMonthly} {size.currency}
                                </td>
                                <td className="px-3 py-2.5 text-xs text-muted-foreground">
                                    {size.regions.length ===
                                    catalog.regions.length
                                        ? 'All regions'
                                        : size.regions
                                              .map(regionName)
                                              .join(', ')}
                                </td>
                                <td className="px-3 py-2.5 text-right whitespace-nowrap">
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        onClick={() => edit(size)}
                                    >
                                        {size.available ? 'Edit' : 'Offer again'}
                                    </Button>
                                    {size.available ? (
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            className="text-destructive"
                                            onClick={() =>
                                                router.post(
                                                    `/admin/providers/sizes/${size.id}/hide`,
                                                    {},
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            Hide
                                        </Button>
                                    ) : null}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            ) : (
                <p className="rounded-lg border border-dashed bg-muted/30 px-4 py-3 text-sm text-muted-foreground">
                    No {catalog.label} products yet. Until you add one,{' '}
                    {catalog.label} has no sizes on the create page.
                </p>
            )}

            {catalog.regions.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    Connect a {catalog.label} account and refresh the catalog
                    to load its regions before adding products.
                </p>
            ) : (
                <form
                    onSubmit={save}
                    className="grid gap-4 rounded-lg border bg-card p-5 sm:grid-cols-4"
                >
                    <div className="grid gap-1.5">
                        <Label htmlFor={`${catalog.type}-slug`}>
                            Product ID
                        </Label>
                        <Input
                            id={`${catalog.type}-slug`}
                            value={form.data.slug}
                            onChange={(e) => form.setData('slug', e.target.value)}
                            placeholder="V91"
                            required
                            maxLength={50}
                        />
                        <InputError message={form.errors.slug} />
                    </div>
                    <div className="grid gap-1.5 sm:col-span-3">
                        <Label htmlFor={`${catalog.type}-name`}>Name</Label>
                        <Input
                            id={`${catalog.type}-name`}
                            value={form.data.name}
                            onChange={(e) => form.setData('name', e.target.value)}
                            placeholder="Cloud VPS 10"
                            required
                            maxLength={80}
                        />
                        <InputError message={form.errors.name} />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor={`${catalog.type}-cpus`}>vCPU</Label>
                        <Input
                            id={`${catalog.type}-cpus`}
                            type="number"
                            min={1}
                            value={form.data.cpus}
                            onChange={(e) => form.setData('cpus', e.target.value)}
                            required
                        />
                        <InputError message={form.errors.cpus} />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor={`${catalog.type}-memory`}>
                            Memory (GB)
                        </Label>
                        <Input
                            id={`${catalog.type}-memory`}
                            type="number"
                            min={0.5}
                            step={0.5}
                            value={form.data.memory_gb}
                            onChange={(e) =>
                                form.setData('memory_gb', e.target.value)
                            }
                            required
                        />
                        <InputError message={form.errors.memory_gb} />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor={`${catalog.type}-disk`}>Disk (GB)</Label>
                        <Input
                            id={`${catalog.type}-disk`}
                            type="number"
                            min={1}
                            value={form.data.disk_gb}
                            onChange={(e) =>
                                form.setData('disk_gb', e.target.value)
                            }
                            required
                        />
                        <InputError message={form.errors.disk_gb} />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor={`${catalog.type}-price`}>
                            Cost per month
                        </Label>
                        <div className="flex gap-2">
                            <Input
                                id={`${catalog.type}-price`}
                                type="number"
                                min={0}
                                step="0.01"
                                value={form.data.price_monthly}
                                onChange={(e) =>
                                    form.setData('price_monthly', e.target.value)
                                }
                                required
                            />
                            <select
                                aria-label="Currency"
                                className={SELECT}
                                value={form.data.currency}
                                onChange={(e) =>
                                    form.setData('currency', e.target.value)
                                }
                            >
                                <option value="EUR">EUR</option>
                                <option value="USD">USD</option>
                            </select>
                        </div>
                        <InputError message={form.errors.price_monthly} />
                    </div>
                    <fieldset className="grid gap-2 sm:col-span-4">
                        <legend className="mb-1 text-sm font-medium">
                            Regions
                        </legend>
                        <div className="flex flex-wrap gap-x-4 gap-y-2">
                            {catalog.regions.map((region) => (
                                <label
                                    key={region.slug}
                                    className="flex items-center gap-2 text-sm"
                                >
                                    <input
                                        type="checkbox"
                                        checked={form.data.regions.includes(
                                            region.slug,
                                        )}
                                        onChange={() => toggleRegion(region.slug)}
                                    />
                                    {region.name}
                                </label>
                            ))}
                        </div>
                        <p className="text-xs text-muted-foreground">
                            {catalog.label} charges extra in some regions.
                            Tick only regions where this cost applies.
                        </p>
                        <InputError message={form.errors.regions} />
                    </fieldset>
                    <div className="flex gap-2 sm:col-span-4">
                        <Button disabled={form.processing}>Save product</Button>
                        {form.data.slug !== '' ? (
                            <Button
                                type="button"
                                variant="ghost"
                                onClick={() => form.reset()}
                            >
                                Clear
                            </Button>
                        ) : null}
                    </div>
                </form>
            )}
        </section>
    );
}
