import { router, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

export type ManagedPlan = {
    ulid: string;
    name: string;
    providerType: string;
    providerLabel: string;
    sizeSlug: string;
    sizeName: string | null;
    cost: string | null;
    priceMonthly: string;
    stripePriceId: string | null;
    margin: { amount: string; percent: string } | null;
    isActive: boolean;
    available: boolean;
    sort: number;
    servers: number;
};

export type ManagedSize = {
    providerType: string;
    providerLabel: string;
    slug: string;
    name: string;
    cpus: number;
    memoryMb: number;
    diskGb: number;
    cost: string;
    suggestedPrice: string | null;
};

function specs(s: ManagedSize): string {
    const memory =
        s.memoryMb >= 1024
            ? `${(s.memoryMb / 1024).toFixed(s.memoryMb % 1024 === 0 ? 0 : 1)} GB`
            : `${s.memoryMb} MB`;

    return `${s.cpus} vCPU · ${memory} · ${s.diskGb} GB`;
}

function saleStatus(plan: ManagedPlan): string {
    if (!plan.isActive) {
        return 'Off';
    }

    return plan.available
        ? 'On sale'
        : 'Not on sale until its Stripe price is set';
}

function PlanRow({ plan }: { plan: ManagedPlan }) {
    const form = useForm({
        name: plan.name,
        price_monthly: plan.priceMonthly,
        stripe_price_id: plan.stripePriceId ?? '',
        is_active: plan.isActive,
        sort: plan.sort,
    });

    const save = (event: FormEvent) => {
        event.preventDefault();
        form.transform((d) => ({
            ...d,
            stripe_price_id:
                d.stripe_price_id.trim() === ''
                    ? null
                    : d.stripe_price_id.trim(),
        }));
        form.put(`/admin/managed-plans/${plan.ulid}`, { preserveScroll: true });
    };

    return (
        <form
            onSubmit={save}
            className="grid items-start gap-3 border-b p-4 last:border-b-0 lg:grid-cols-[1.2fr_1fr_0.8fr_1.4fr_auto]"
        >
            <div className="grid gap-1.5">
                <Label htmlFor={`mp-name-${plan.ulid}`}>Name</Label>
                <Input
                    id={`mp-name-${plan.ulid}`}
                    value={form.data.name}
                    onChange={(e) => form.setData('name', e.target.value)}
                />
                <InputError message={form.errors.name} />
            </div>
            <div className="text-sm">
                <div className="text-xs text-muted-foreground">Size</div>
                <div className="mt-1.5 font-medium">
                    {plan.providerLabel} · {plan.sizeName ?? plan.sizeSlug}
                </div>
                <div className="text-xs text-muted-foreground">
                    Costs ${plan.cost ?? '—'} / month
                    {plan.margin
                        ? ` · margin $${plan.margin.amount} (${plan.margin.percent}%)`
                        : ''}
                </div>
            </div>
            <div className="grid gap-1.5">
                <Label htmlFor={`mp-price-${plan.ulid}`}>
                    Price / month ($)
                </Label>
                <Input
                    id={`mp-price-${plan.ulid}`}
                    inputMode="decimal"
                    value={form.data.price_monthly}
                    onChange={(e) =>
                        form.setData('price_monthly', e.target.value)
                    }
                />
                <InputError message={form.errors.price_monthly} />
            </div>
            <div className="grid gap-1.5">
                <Label htmlFor={`mp-stripe-${plan.ulid}`}>
                    Stripe monthly price ID
                </Label>
                <Input
                    id={`mp-stripe-${plan.ulid}`}
                    placeholder="price_…"
                    value={form.data.stripe_price_id}
                    onChange={(e) =>
                        form.setData('stripe_price_id', e.target.value)
                    }
                />
                <InputError message={form.errors.stripe_price_id} />
                <span className="text-xs text-muted-foreground">
                    {saleStatus(plan)} · {plan.servers}{' '}
                    {plan.servers === 1 ? 'server' : 'servers'} bought
                </span>
            </div>
            <div className="flex flex-col gap-2 pt-6">
                <label className="flex items-center gap-2 text-sm">
                    <input
                        type="checkbox"
                        checked={form.data.is_active}
                        onChange={(e) =>
                            form.setData('is_active', e.target.checked)
                        }
                    />
                    Sell
                </label>
                <div className="flex gap-2">
                    <Button
                        size="sm"
                        disabled={form.processing || !form.isDirty}
                    >
                        Save
                    </Button>
                    {plan.servers === 0 ? (
                        <Button
                            type="button"
                            size="sm"
                            variant="ghost"
                            onClick={() =>
                                router.delete(
                                    `/admin/managed-plans/${plan.ulid}`,
                                    {
                                        preserveScroll: true,
                                    },
                                )
                            }
                        >
                            Delete
                        </Button>
                    ) : null}
                </div>
            </div>
        </form>
    );
}

function NewPlanForm({
    sizes,
    taken,
}: {
    sizes: ManagedSize[];
    taken: Set<string>;
}) {
    const open = sizes.filter((s) => !taken.has(`${s.providerType}/${s.slug}`));
    const form = useForm({
        name: '',
        provider_type: '',
        size_slug: '',
        price_monthly: '',
        stripe_price_id: '',
        is_active: true,
    });
    const chosen = open.find(
        (s) =>
            s.providerType === form.data.provider_type &&
            s.slug === form.data.size_slug,
    );

    const add = (event: FormEvent) => {
        event.preventDefault();
        form.transform((d) => ({
            ...d,
            stripe_price_id:
                d.stripe_price_id.trim() === ''
                    ? null
                    : d.stripe_price_id.trim(),
        }));
        form.post('/admin/managed-plans', {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    };

    if (open.length === 0) {
        return (
            <p className="p-4 text-sm text-muted-foreground">
                Every available size has a managed plan. Sync a provider&apos;s
                catalog to sell new sizes.
            </p>
        );
    }

    return (
        <form
            onSubmit={add}
            className="grid items-start gap-3 bg-muted/30 p-4 lg:grid-cols-[1.4fr_1fr_0.8fr_1.4fr_auto]"
        >
            <div className="grid gap-1.5">
                <Label htmlFor="mp-new-size">Provider size</Label>
                <select
                    id="mp-new-size"
                    value={
                        chosen ? `${chosen.providerType}/${chosen.slug}` : ''
                    }
                    onChange={(e) => {
                        const size = open.find(
                            (s) =>
                                `${s.providerType}/${s.slug}` ===
                                e.target.value,
                        );
                        form.setData((d) => ({
                            ...d,
                            provider_type: size?.providerType ?? '',
                            size_slug: size?.slug ?? '',
                            name: d.name === '' && size ? size.name : d.name,
                            price_monthly:
                                d.price_monthly === '' && size?.suggestedPrice
                                    ? size.suggestedPrice
                                    : d.price_monthly,
                        }));
                    }}
                    className="h-9 rounded-md border border-input bg-background px-2.5 text-sm shadow-2xs"
                >
                    <option value="">Choose a size</option>
                    {open.map((s) => (
                        <option
                            key={`${s.providerType}/${s.slug}`}
                            value={`${s.providerType}/${s.slug}`}
                        >
                            {s.providerLabel} · {s.name} ({specs(s)}) · costs $
                            {s.cost}
                        </option>
                    ))}
                </select>
                <InputError
                    message={form.errors.size_slug ?? form.errors.provider_type}
                />
            </div>
            <div className="grid gap-1.5">
                <Label htmlFor="mp-new-name">Name</Label>
                <Input
                    id="mp-new-name"
                    placeholder="Basic"
                    value={form.data.name}
                    onChange={(e) => form.setData('name', e.target.value)}
                />
                <InputError message={form.errors.name} />
            </div>
            <div className="grid gap-1.5">
                <Label htmlFor="mp-new-price">Price / month ($)</Label>
                <Input
                    id="mp-new-price"
                    inputMode="decimal"
                    value={form.data.price_monthly}
                    onChange={(e) =>
                        form.setData('price_monthly', e.target.value)
                    }
                />
                <InputError message={form.errors.price_monthly} />
                {chosen?.suggestedPrice ? (
                    <span className="text-xs text-muted-foreground">
                        Markup suggests ${chosen.suggestedPrice}
                    </span>
                ) : null}
            </div>
            <div className="grid gap-1.5">
                <Label htmlFor="mp-new-stripe">Stripe monthly price ID</Label>
                <Input
                    id="mp-new-stripe"
                    placeholder="price_…"
                    value={form.data.stripe_price_id}
                    onChange={(e) =>
                        form.setData('stripe_price_id', e.target.value)
                    }
                />
                <InputError message={form.errors.stripe_price_id} />
            </div>
            <div className="pt-6">
                <Button
                    size="sm"
                    disabled={form.processing || chosen === undefined}
                >
                    Add plan
                </Button>
            </div>
        </form>
    );
}

/** Admin: the sizes sold as managed servers, each a fixed monthly price billed per server. */
export function ManagedPlansAdmin({
    plans,
    sizes,
}: {
    plans: ManagedPlan[];
    sizes: ManagedSize[];
}) {
    const taken = new Set(plans.map((p) => `${p.providerType}/${p.sizeSlug}`));

    return (
        <section className="flex max-w-6xl flex-col gap-3">
            <div>
                <h2 className="text-xl font-semibold tracking-tight">
                    Managed server plans
                </h2>
                <p className="mt-1 max-w-prose text-sm text-muted-foreground">
                    The sizes sold as managed servers. Each server a team buys
                    is its own monthly Stripe subscription at the plan&apos;s
                    price, on any platform plan, Free included. Deleting the
                    server cancels it and credits the unused days. Servers keep
                    the price they were bought at. Create a recurring monthly
                    USD price in Stripe for each plan and paste its ID here.
                </p>
            </div>
            <div className="overflow-hidden rounded-lg border bg-card">
                {plans.length === 0 ? (
                    <p className="border-b p-4 text-sm text-muted-foreground">
                        No managed server plans yet, so managed servers
                        can&apos;t be bought.
                    </p>
                ) : (
                    plans.map((plan) => <PlanRow key={plan.ulid} plan={plan} />)
                )}
                <NewPlanForm sizes={sizes} taken={taken} />
            </div>
        </section>
    );
}
