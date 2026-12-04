import { Head, Link, router, useForm } from '@inertiajs/react';
import {
    Check,
    Cloud,
    Cpu,
    CreditCard,
    Globe,
    HardDrive,
    KeyRound,
    Lock,
    MemoryStick,
    RefreshCw,
    Server,
} from 'lucide-react';
import { type FormEvent, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { EmptyState } from '@/components/upentra/empty-state';
import {
    PlanLimitAlert,
    type QuotaStatus,
} from '@/components/upentra/plan-limit-alert';
import { cn } from '@/lib/utils';

type Mode = 'managed' | 'own_provider' | 'byo';
type Option = { value: string; label: string };
type Account = { ulid: string; name: string; type: string; typeLabel: string };
type Size = {
    slug: string;
    name: string;
    cpus: number;
    memoryMb: number;
    diskGb: number;
    priceMonthly: string;
    /** Monthly price of a managed server of this size; null when the size isn't sold as managed. */
    managedPriceMonthly: string | null;
    /** Name of the managed server plan for this size. */
    managedPlan: string | null;
    currency: string;
    regions: string[];
};
type Catalog = Record<
    string,
    { regions: { slug: string; name: string }[]; sizes: Size[] }
>;
type BillingGate = {
    required: boolean;
    gatewayConfigured: boolean;
    hasOverdueInvoice: boolean;
    canProvision: boolean;
};

const modeCards: {
    mode: Mode;
    key: 'managed' | 'ownProvider' | 'byo';
    title: string;
    body: string;
    icon: typeof Cloud;
}[] = [
    {
        mode: 'managed',
        key: 'managed',
        title: 'Managed server',
        body: 'We create and run it for you. Billed monthly per server, no provider account needed.',
        icon: Cloud,
    },
    {
        mode: 'own_provider',
        key: 'ownProvider',
        title: 'Your provider account',
        body: 'Create it in your DigitalOcean, Hetzner or Contabo account. You pay them directly.',
        icon: KeyRound,
    },
    {
        mode: 'byo',
        key: 'byo',
        title: 'A server you already have',
        body: 'Any Ubuntu 24.04 machine you can reach as root over SSH.',
        icon: Server,
    },
];

function money(amount: string, currency: string): string {
    return new Intl.NumberFormat(undefined, {
        style: 'currency',
        currency,
    }).format(Number(amount));
}

export default function CreateServer({
    modes,
    managedTypes,
    providerAccounts,
    catalog,
    catalogErrors = {},
    quota,
    billingGate,
}: {
    modes: { managed: boolean; ownProvider: boolean; byo: boolean };
    managedTypes: Option[];
    providerAccounts: Account[];
    catalog: Catalog;
    catalogErrors?: Record<string, string>;
    quota?: QuotaStatus;
    billingGate?: BillingGate;
}) {
    const [syncing, setSyncing] = useState(false);
    // "Bring your own server" sends people back here with ?mode=own_provider&account=…
    const query =
        typeof window !== 'undefined'
            ? new URLSearchParams(window.location.search)
            : new URLSearchParams();
    const queryAccount = providerAccounts.find(
        (a) => a.ulid === query.get('account'),
    );
    const queryMode = (['managed', 'own_provider', 'byo'] as const).find(
        (m) =>
            m === query.get('mode') &&
            modes[modeCards.find((c) => c.mode === m)!.key],
    );
    const form = useForm({
        mode: (queryMode ?? '') as Mode | '',
        name: '',
        provider_type: managedTypes[0]?.value ?? '',
        provider_account: queryAccount?.ulid ?? providerAccounts[0]?.ulid ?? '',
        region: '',
        size: '',
        ipv4: '',
        ssh_port: '22',
    });
    const { data, setData, errors, processing } = form;
    // Billing errors (plan limit, missing card) come back on keys outside the form.
    const billingErrors = errors as Record<string, string | undefined>;

    const available = modeCards.filter((card) => modes[card.key]);
    const providerType =
        data.mode === 'managed'
            ? data.provider_type
            : (providerAccounts.find((a) => a.ulid === data.provider_account)
                  ?.type ?? '');
    const typeCatalog = catalog[providerType] ?? { regions: [], sizes: [] };
    // Managed servers are sold only in the sizes that have a managed plan.
    const sizes = typeCatalog.sizes.filter(
        (s) =>
            (data.region === '' || s.regions.includes(data.region)) &&
            (data.mode !== 'managed' || s.managedPriceMonthly !== null),
    );
    const selectedMode = available.find((c) => c.mode === data.mode);
    const selectedRegion = typeCatalog.regions.find(
        (r) => r.slug === data.region,
    );
    const selectedSize = sizes.find((s) => s.slug === data.size);
    const estimatedMonthly = selectedSize
        ? data.mode === 'managed' && selectedSize.managedPriceMonthly !== null
            ? money(selectedSize.managedPriceMonthly, selectedSize.currency)
            : money(selectedSize.priceMonthly, selectedSize.currency)
        : null;

    const managedPaymentBlocked =
        data.mode === 'managed' &&
        billingGate !== undefined &&
        !billingGate.canProvision;
    // Each managed server is paid for at checkout, so only these stop a team from buying one.
    const managedGateTitle = billingGate?.gatewayConfigured
        ? 'Pay the overdue invoice first'
        : "Managed servers can't be bought yet";
    const managedGateMessage = billingGate?.gatewayConfigured
        ? 'Your team has an overdue invoice. Pay it in Billing before creating new managed servers.'
        : 'Managed server billing is not configured yet. A platform SuperAdmin must configure Stripe in Admin → Settings.';
    const submitLabel = managedPaymentBlocked
        ? 'Not available yet'
        : data.mode === 'byo'
          ? 'Add server'
          : data.mode === 'managed' && billingGate?.required !== false
            ? 'Continue to payment'
            : 'Create server';

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post('/servers');
    };

    if (available.length === 0) {
        return (
            <div className="p-6 lg:p-8">
                <EmptyState
                    title="Adding servers is turned off"
                    description="New servers can't be added right now. Contact support if you need one."
                />
            </div>
        );
    }

    return (
        <>
            <Head title="Add server" />
            <form
                onSubmit={submit}
                className="mx-auto flex w-full max-w-6xl flex-1 flex-col gap-6 p-6 lg:p-8"
            >
                <div className="flex flex-wrap items-end justify-between gap-4 border-b pb-5">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight sm:text-3xl">
                            Add server
                        </h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Provision a new cloud instance or connect an
                            existing Ubuntu 24.04 host.
                        </p>
                    </div>
                    <Link
                        href="/servers"
                        className="text-sm font-medium text-muted-foreground hover:text-foreground"
                    >
                        Back to servers
                    </Link>
                </div>

                {/* The platform plan limits own-provider and BYO servers; managed ones are paid per server. */}
                {data.mode !== 'managed' ? (
                    <PlanLimitAlert quota={quota} />
                ) : null}

                <div className="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_320px]">
                    <div className="flex flex-col gap-6">
                        {/* Step 1: Deployment Mode */}
                        <section className="flex flex-col gap-3">
                            <div className="flex items-center gap-2.5">
                                <span className="flex size-6 items-center justify-center rounded-full bg-signal/10 text-xs font-semibold text-signal">
                                    1
                                </span>
                                <h2 className="text-sm font-semibold tracking-tight">
                                    Deployment type
                                </h2>
                            </div>

                            <fieldset className="grid gap-3 sm:grid-cols-3">
                                <legend className="sr-only">
                                    Way to add a server
                                </legend>
                                {available.map((card) => {
                                    const active = data.mode === card.mode;
                                    return (
                                        <label
                                            key={card.mode}
                                            className={cn(
                                                'relative flex cursor-pointer flex-col gap-2.5 rounded-xl border bg-card p-4 transition-all has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-ring',
                                                active
                                                    ? 'border-signal bg-signal/[0.03] shadow-xs ring-1 ring-signal'
                                                    : 'hover:border-foreground/25 hover:bg-muted/30',
                                            )}
                                        >
                                            <input
                                                type="radio"
                                                name="mode"
                                                value={card.mode}
                                                checked={active}
                                                onChange={() =>
                                                    setData((d) => ({
                                                        ...d,
                                                        mode: card.mode,
                                                        region: '',
                                                        size: '',
                                                    }))
                                                }
                                                className="sr-only"
                                            />
                                            <div className="flex items-center justify-between gap-2">
                                                <div
                                                    className={cn(
                                                        'flex size-9 items-center justify-center rounded-lg border transition-colors',
                                                        active
                                                            ? 'border-signal/30 bg-signal/10 text-signal'
                                                            : 'bg-muted/50 text-muted-foreground',
                                                    )}
                                                >
                                                    <card.icon
                                                        className="size-4"
                                                        aria-hidden="true"
                                                    />
                                                </div>
                                                {active ? (
                                                    <span className="flex size-5 items-center justify-center rounded-full bg-signal text-white">
                                                        <Check className="size-3" />
                                                    </span>
                                                ) : card.mode === 'managed' ? (
                                                    <span className="rounded-full bg-signal/10 px-2 py-0.5 text-[11px] font-medium text-signal">
                                                        Monthly
                                                    </span>
                                                ) : null}
                                            </div>
                                            <div>
                                                <div className="text-sm font-semibold">
                                                    {card.title}
                                                </div>
                                                <p className="mt-1 text-xs leading-relaxed text-muted-foreground">
                                                    {card.body}
                                                </p>
                                            </div>
                                        </label>
                                    );
                                })}
                            </fieldset>
                            <InputError message={errors.mode} />
                        </section>

                        {data.mode !== '' ? (
                            <>
                                {managedPaymentBlocked ? (
                                    <div className="flex flex-wrap items-center justify-between gap-4 rounded-xl border border-amber-500/35 bg-amber-500/10 p-4">
                                        <div className="flex items-start gap-3">
                                            <div className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-amber-500/15 text-amber-600">
                                                <Lock className="size-4" />
                                            </div>
                                            <div>
                                                <div className="text-sm font-semibold text-foreground">
                                                    {managedGateTitle}
                                                </div>
                                                <p className="mt-0.5 text-xs text-muted-foreground">
                                                    {managedGateMessage}
                                                </p>
                                            </div>
                                        </div>
                                        {billingGate?.gatewayConfigured ? (
                                            <Link
                                                href="/billing"
                                                className="inline-flex shrink-0 items-center gap-1.5 rounded-md bg-signal px-3.5 py-2 text-xs font-semibold text-white hover:opacity-90"
                                            >
                                                <CreditCard className="size-3.5" />
                                                Go to Billing
                                            </Link>
                                        ) : null}
                                    </div>
                                ) : null}

                                {/* Step 2: Identity & Location */}
                                <section className="flex flex-col gap-5 rounded-xl border bg-card p-5 shadow-2xs">
                                    <div className="flex items-center gap-2.5 border-b pb-3.5">
                                        <span className="flex size-6 items-center justify-center rounded-full bg-signal/10 text-xs font-semibold text-signal">
                                            2
                                        </span>
                                        <div>
                                            <h2 className="text-sm font-semibold tracking-tight">
                                                Server details &amp; location
                                            </h2>
                                            <p className="text-xs text-muted-foreground">
                                                Set your hostname and where the
                                                server should run.
                                            </p>
                                        </div>
                                    </div>

                                    <div className="grid gap-5 sm:grid-cols-2">
                                        <div className="grid gap-2">
                                            <Label htmlFor="name">
                                                Server name
                                            </Label>
                                            <Input
                                                id="name"
                                                value={data.name}
                                                onChange={(e) =>
                                                    setData(
                                                        'name',
                                                        e.target.value.toLowerCase(),
                                                    )
                                                }
                                                placeholder="web-1"
                                                maxLength={56}
                                                required
                                            />
                                            <p className="text-xs text-muted-foreground">
                                                Lowercase letters, numbers, and
                                                dashes.
                                            </p>
                                            <InputError message={errors.name} />
                                        </div>

                                        {data.mode === 'byo' ? (
                                            <div className="grid gap-4 sm:grid-cols-[1fr_7.5rem]">
                                                <div className="grid gap-2">
                                                    <Label htmlFor="ipv4">
                                                        Public IPv4 address
                                                    </Label>
                                                    <Input
                                                        id="ipv4"
                                                        value={data.ipv4}
                                                        onChange={(e) =>
                                                            setData(
                                                                'ipv4',
                                                                e.target.value.trim(),
                                                            )
                                                        }
                                                        placeholder="203.0.113.7"
                                                        required
                                                    />
                                                    <InputError
                                                        message={errors.ipv4}
                                                    />
                                                </div>
                                                <div className="grid gap-2">
                                                    <Label htmlFor="ssh_port">
                                                        SSH port
                                                    </Label>
                                                    <Input
                                                        id="ssh_port"
                                                        inputMode="numeric"
                                                        value={data.ssh_port}
                                                        onChange={(e) =>
                                                            setData(
                                                                'ssh_port',
                                                                e.target.value,
                                                            )
                                                        }
                                                    />
                                                    <InputError
                                                        message={
                                                            errors.ssh_port
                                                        }
                                                    />
                                                </div>
                                            </div>
                                        ) : (
                                            <div className="grid gap-2">
                                                <div className="flex items-center justify-between">
                                                    <Label htmlFor="region">
                                                        Region
                                                    </Label>
                                                    {providerType !== '' && (
                                                        <button
                                                            type="button"
                                                            disabled={syncing}
                                                            onClick={() => {
                                                                setSyncing(
                                                                    true,
                                                                );
                                                                router.post(
                                                                    '/servers/sync-catalog',
                                                                    {
                                                                        provider_type:
                                                                            providerType,
                                                                    },
                                                                    {
                                                                        preserveScroll: true,
                                                                        onFinish:
                                                                            () =>
                                                                                setSyncing(
                                                                                    false,
                                                                                ),
                                                                    },
                                                                );
                                                            }}
                                                            className="inline-flex items-center gap-1 text-xs font-medium text-muted-foreground hover:text-foreground disabled:opacity-50"
                                                        >
                                                            <RefreshCw
                                                                className={cn(
                                                                    'size-3',
                                                                    syncing &&
                                                                        'animate-spin',
                                                                )}
                                                            />
                                                            {syncing
                                                                ? 'Syncing…'
                                                                : 'Refresh regions'}
                                                        </button>
                                                    )}
                                                </div>
                                                <select
                                                    id="region"
                                                    value={data.region}
                                                    onChange={(e) =>
                                                        setData((d) => ({
                                                            ...d,
                                                            region: e.target
                                                                .value,
                                                            size: '',
                                                        }))
                                                    }
                                                    className="h-9 rounded-md border border-input bg-background px-2.5 text-sm shadow-2xs focus:border-signal focus:ring-1 focus:ring-signal focus:outline-none"
                                                    required
                                                >
                                                    <option value="" disabled>
                                                        {typeCatalog.regions
                                                            .length === 0
                                                            ? 'No regions available — click Refresh regions'
                                                            : 'Choose a region'}
                                                    </option>
                                                    {typeCatalog.regions.map(
                                                        (r) => (
                                                            <option
                                                                key={r.slug}
                                                                value={r.slug}
                                                            >
                                                                {r.name} (
                                                                {r.slug})
                                                            </option>
                                                        ),
                                                    )}
                                                </select>
                                                <p className="text-xs text-muted-foreground">
                                                    Select the datacenter
                                                    closest to your users.
                                                </p>
                                                {catalogErrors[
                                                    providerType
                                                ] && (
                                                    <InputError
                                                        message={`Could not load regions: ${catalogErrors[providerType]}`}
                                                    />
                                                )}
                                                <InputError
                                                    message={errors.region}
                                                />
                                            </div>
                                        )}
                                    </div>

                                    {data.mode === 'managed' &&
                                        managedTypes.length > 1 && (
                                            <div className="grid max-w-sm gap-2 border-t pt-4">
                                                <Label htmlFor="provider_type">
                                                    Cloud network
                                                </Label>
                                                <select
                                                    id="provider_type"
                                                    value={data.provider_type}
                                                    onChange={(e) =>
                                                        setData((d) => ({
                                                            ...d,
                                                            provider_type:
                                                                e.target.value,
                                                            region: '',
                                                            size: '',
                                                        }))
                                                    }
                                                    className="h-9 rounded-md border border-input bg-background px-2.5 text-sm shadow-2xs"
                                                >
                                                    {managedTypes.map(
                                                        (t, index) => (
                                                            <option
                                                                key={t.value}
                                                                value={t.value}
                                                            >
                                                                {`Managed Cloud ${index + 1}`}
                                                            </option>
                                                        ),
                                                    )}
                                                </select>
                                                <InputError
                                                    message={
                                                        errors.provider_type
                                                    }
                                                />
                                            </div>
                                        )}

                                    {data.mode === 'own_provider' &&
                                        (providerAccounts.length === 0 ? (
                                            <div className="rounded-lg border border-dashed bg-muted/30 p-3.5 text-sm text-muted-foreground">
                                                Connect a provider account
                                                first:{' '}
                                                <Link
                                                    className="font-medium text-signal underline"
                                                    href="/servers/create/provider"
                                                >
                                                    choose a cloud provider
                                                </Link>
                                                .
                                            </div>
                                        ) : (
                                            <div className="grid max-w-sm gap-2 border-t pt-4">
                                                <Label htmlFor="provider_account">
                                                    Provider account
                                                </Label>
                                                <select
                                                    id="provider_account"
                                                    value={
                                                        data.provider_account
                                                    }
                                                    onChange={(e) =>
                                                        setData((d) => ({
                                                            ...d,
                                                            provider_account:
                                                                e.target.value,
                                                            region: '',
                                                            size: '',
                                                        }))
                                                    }
                                                    className="h-9 rounded-md border border-input bg-background px-2.5 text-sm shadow-2xs"
                                                >
                                                    {providerAccounts.map(
                                                        (a) => (
                                                            <option
                                                                key={a.ulid}
                                                                value={a.ulid}
                                                            >
                                                                {a.name} (
                                                                {a.typeLabel})
                                                            </option>
                                                        ),
                                                    )}
                                                </select>
                                                <InputError
                                                    message={
                                                        errors.provider_account
                                                    }
                                                />
                                                <Link
                                                    href="/servers/create/provider"
                                                    className="text-xs font-medium text-signal hover:underline"
                                                >
                                                    Connect another provider
                                                    account
                                                </Link>
                                            </div>
                                        ))}
                                </section>

                                {/* Step 3: Size Selection */}
                                {data.mode !== 'byo' && data.region !== '' ? (
                                    <section className="flex flex-col gap-4 rounded-xl border bg-card p-5 shadow-2xs">
                                        <div className="flex items-center justify-between gap-2 border-b pb-3.5">
                                            <div className="flex items-center gap-2.5">
                                                <span className="flex size-6 items-center justify-center rounded-full bg-signal/10 text-xs font-semibold text-signal">
                                                    3
                                                </span>
                                                <div>
                                                    <h2 className="text-sm font-semibold tracking-tight">
                                                        Choose server size
                                                    </h2>
                                                    <p className="text-xs text-muted-foreground">
                                                        Select compute, memory,
                                                        and NVMe storage
                                                        capacity.
                                                    </p>
                                                </div>
                                            </div>
                                            <span className="text-xs text-muted-foreground tabular-nums">
                                                {sizes.length} plans
                                            </span>
                                        </div>

                                        <fieldset className="grid gap-2.5">
                                            <legend className="sr-only">
                                                Size
                                            </legend>
                                            {sizes.map((s) => {
                                                const active =
                                                    data.size === s.slug;
                                                const priceText = money(
                                                    data.mode === 'managed' &&
                                                        s.managedPriceMonthly !==
                                                            null
                                                        ? s.managedPriceMonthly
                                                        : s.priceMonthly,
                                                    s.currency,
                                                );

                                                return (
                                                    <label
                                                        key={s.slug}
                                                        className={cn(
                                                            'flex cursor-pointer items-center justify-between gap-4 rounded-lg border px-4 py-3 transition-all',
                                                            active
                                                                ? 'border-signal bg-signal/[0.04] ring-1 ring-signal'
                                                                : 'hover:border-foreground/25 hover:bg-muted/30',
                                                        )}
                                                    >
                                                        <div className="flex items-center gap-3.5">
                                                            <input
                                                                type="radio"
                                                                name="size"
                                                                aria-label={
                                                                    s.name
                                                                }
                                                                checked={active}
                                                                onChange={() =>
                                                                    setData(
                                                                        'size',
                                                                        s.slug,
                                                                    )
                                                                }
                                                                className="size-4 accent-[var(--signal)]"
                                                            />
                                                            <div>
                                                                <div className="text-sm font-semibold">
                                                                    {data.mode ===
                                                                        'managed' &&
                                                                    s.managedPlan
                                                                        ? s.managedPlan
                                                                        : s.name}
                                                                </div>
                                                                <div className="mt-0.5 flex flex-wrap items-center gap-3 text-xs text-muted-foreground tabular-nums">
                                                                    <span className="inline-flex items-center gap-1">
                                                                        <Cpu className="size-3.5" />
                                                                        {s.cpus}{' '}
                                                                        vCPU
                                                                    </span>
                                                                    <span className="inline-flex items-center gap-1">
                                                                        <MemoryStick className="size-3.5" />
                                                                        {s.memoryMb >=
                                                                        1024
                                                                            ? `${(s.memoryMb / 1024).toFixed(s.memoryMb % 1024 === 0 ? 0 : 1)} GB RAM`
                                                                            : `${s.memoryMb} MB RAM`}
                                                                    </span>
                                                                    <span className="inline-flex items-center gap-1">
                                                                        <HardDrive className="size-3.5" />
                                                                        {
                                                                            s.diskGb
                                                                        }{' '}
                                                                        GB SSD
                                                                    </span>
                                                                </div>
                                                            </div>
                                                        </div>
                                                        <div className="text-right tabular-nums">
                                                            <div className="text-sm font-semibold">
                                                                {priceText}
                                                            </div>
                                                            <div className="text-[11px] text-muted-foreground">
                                                                per month
                                                            </div>
                                                        </div>
                                                    </label>
                                                );
                                            })}
                                        </fieldset>
                                        {sizes.length === 0 ? (
                                            <p className="text-sm text-muted-foreground">
                                                {data.mode === 'managed'
                                                    ? 'No managed server plans are sold in this region yet. Try another region.'
                                                    : 'No sizes are offered in this region.'}
                                            </p>
                                        ) : null}
                                        <InputError message={errors.size} />
                                        {billingErrors.payment ? (
                                            <p className="text-sm text-halt">
                                                {billingErrors.payment}{' '}
                                                <a
                                                    href="/billing"
                                                    className="underline"
                                                >
                                                    Go to Billing
                                                </a>
                                            </p>
                                        ) : null}
                                    </section>
                                ) : null}

                                <PlanLimitAlert message={billingErrors.plan} />

                                <div className="lg:hidden">
                                    <Button
                                        disabled={
                                            processing || managedPaymentBlocked
                                        }
                                        className="w-full"
                                    >
                                        {submitLabel}
                                    </Button>
                                </div>
                            </>
                        ) : null}
                    </div>

                    {/* Right Sticky Summary Card */}
                    <aside className="sticky top-6 hidden flex-col gap-4 rounded-xl border bg-card p-5 shadow-2xs lg:flex">
                        <div className="border-b pb-3">
                            <h3 className="text-sm font-semibold">
                                Server summary
                            </h3>
                            <p className="mt-0.5 text-xs text-muted-foreground">
                                Review your configuration before provisioning.
                            </p>
                        </div>

                        <dl className="space-y-3 text-xs">
                            <div className="flex items-center justify-between gap-2">
                                <dt className="text-muted-foreground">Mode</dt>
                                <dd className="font-medium">
                                    {selectedMode?.title ?? 'Not selected'}
                                </dd>
                            </div>
                            <div className="flex items-center justify-between gap-2">
                                <dt className="text-muted-foreground">
                                    Hostname
                                </dt>
                                <dd className="font-mono font-medium">
                                    {data.name || '—'}
                                </dd>
                            </div>
                            {data.mode !== 'byo' ? (
                                <>
                                    <div className="flex items-center justify-between gap-2">
                                        <dt className="inline-flex items-center gap-1 text-muted-foreground">
                                            <Globe className="size-3.5" />
                                            Region
                                        </dt>
                                        <dd className="text-right font-medium">
                                            {selectedRegion
                                                ? `${selectedRegion.name}`
                                                : '—'}
                                        </dd>
                                    </div>
                                    <div className="flex items-center justify-between gap-2">
                                        <dt className="text-muted-foreground">
                                            Plan
                                        </dt>
                                        <dd className="font-medium tabular-nums">
                                            {(data.mode === 'managed'
                                                ? selectedSize?.managedPlan
                                                : null) ??
                                                selectedSize?.name ??
                                                '—'}
                                        </dd>
                                    </div>
                                </>
                            ) : (
                                <div className="flex items-center justify-between gap-2">
                                    <dt className="text-muted-foreground">
                                        IPv4
                                    </dt>
                                    <dd className="font-mono font-medium">
                                        {data.ipv4 || '—'}
                                    </dd>
                                </div>
                            )}
                        </dl>

                        <div className="flex items-baseline justify-between border-t pt-3.5">
                            <span className="text-xs font-medium text-muted-foreground">
                                {data.mode === 'managed'
                                    ? 'Monthly price'
                                    : 'Estimated total'}
                            </span>
                            <div className="text-right tabular-nums">
                                <span className="text-lg font-semibold">
                                    {data.mode === 'byo'
                                        ? 'Included'
                                        : (estimatedMonthly ?? '—')}
                                </span>
                                {estimatedMonthly && data.mode !== 'byo' && (
                                    <span className="ml-1 text-xs text-muted-foreground">
                                        /mo
                                    </span>
                                )}
                            </div>
                        </div>
                        {data.mode === 'managed' ? (
                            <p className="-mt-2 text-[11px] leading-relaxed text-muted-foreground">
                                Billed monthly for this server, separate from
                                your plan. Deleting it ends the billing; unused
                                days are credited to your next invoice.
                            </p>
                        ) : data.mode === 'own_provider' ? (
                            <p className="-mt-2 text-[11px] leading-relaxed text-muted-foreground">
                                Paid to your provider. Counts toward your plan's
                                server limit.
                            </p>
                        ) : null}

                        <Button
                            disabled={
                                processing ||
                                data.mode === '' ||
                                managedPaymentBlocked
                            }
                            className="w-full"
                        >
                            {submitLabel}
                        </Button>
                    </aside>
                </div>
            </form>
        </>
    );
}

CreateServer.layout = {
    breadcrumbs: [
        { title: 'Servers', href: '/servers' },
        { title: 'Add server', href: '/servers/create' },
    ],
};
