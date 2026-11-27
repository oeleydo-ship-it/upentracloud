import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { Cloud, KeyRound, RefreshCw, Server } from 'lucide-react';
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
    /** Customer price of a managed server of this size; null until markup is set. */
    managedPriceMonthly: string | null;
    currency: string;
    regions: string[];
};
type Catalog = Record<
    string,
    { regions: { slug: string; name: string }[]; sizes: Size[] }
>;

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
        body: 'We create it for you. One bill, no provider account needed.',
        icon: Cloud,
    },
    {
        mode: 'own_provider',
        key: 'ownProvider',
        title: 'Your provider account',
        body: 'Create it in your DigitalOcean or Hetzner account. You pay them directly.',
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
}: {
    modes: { managed: boolean; ownProvider: boolean; byo: boolean };
    managedTypes: Option[];
    providerAccounts: Account[];
    catalog: Catalog;
    catalogErrors?: Record<string, string>;
    quota?: QuotaStatus;
}) {
    const { currentTeam } = usePage().props;
    const [syncing, setSyncing] = useState(false);
    const form = useForm({
        mode: '' as Mode | '',
        name: '',
        provider_type: managedTypes[0]?.value ?? '',
        provider_account: providerAccounts[0]?.ulid ?? '',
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
    const sizes = typeCatalog.sizes.filter(
        (s) => data.region === '' || s.regions.includes(data.region),
    );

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
                className="flex flex-1 flex-col gap-8 p-6 lg:p-8"
            >
                <div>
                    <h1 className="text-3xl font-semibold tracking-tight">
                        Add server
                    </h1>
                    <p className="mt-1 text-muted-foreground">
                        Choose where your server should live.
                    </p>
                </div>

                {quota?.reached ? (
                    <PlanLimitAlert quota={quota} className="max-w-4xl" />
                ) : null}

                <fieldset className="grid max-w-4xl gap-3 md:grid-cols-3">
                    <legend className="sr-only">Way to add a server</legend>
                    {available.map((card) => (
                        <label
                            key={card.mode}
                            className={cn(
                                'flex cursor-pointer flex-col gap-2 rounded-lg border bg-card p-4 transition-colors has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-ring',
                                data.mode === card.mode
                                    ? 'border-signal ring-1 ring-signal'
                                    : 'hover:border-input',
                            )}
                        >
                            <input
                                type="radio"
                                name="mode"
                                value={card.mode}
                                checked={data.mode === card.mode}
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
                            <card.icon
                                className="size-5 text-signal"
                                aria-hidden="true"
                            />
                            <span className="font-medium">{card.title}</span>
                            <span className="text-muted-foreground">
                                {card.body}
                            </span>
                        </label>
                    ))}
                </fieldset>
                <InputError message={errors.mode} />

                {data.mode !== '' ? (
                    <div className="flex max-w-4xl flex-col gap-5 rounded-lg border bg-card p-5">
                        <div className="grid max-w-sm gap-2">
                            <Label htmlFor="name">Server name</Label>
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
                                Lowercase letters, numbers and dashes.
                            </p>
                            <InputError message={errors.name} />
                        </div>

                        {data.mode === 'byo' ? (
                            <div className="grid gap-4 sm:grid-cols-[1fr_8rem]">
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
                                    <InputError message={errors.ipv4} />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="ssh_port">SSH port</Label>
                                    <Input
                                        id="ssh_port"
                                        inputMode="numeric"
                                        value={data.ssh_port}
                                        onChange={(e) =>
                                            setData('ssh_port', e.target.value)
                                        }
                                    />
                                    <InputError message={errors.ssh_port} />
                                </div>
                            </div>
                        ) : (
                            <>
                                {data.mode === 'managed' ? (
                                    <div className="grid max-w-sm gap-2">
                                        <Label htmlFor="provider_type">
                                            Provider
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
                                            className="h-9 rounded-md border border-input bg-card px-2"
                                        >
                                            {managedTypes.map((t) => (
                                                <option
                                                    key={t.value}
                                                    value={t.value}
                                                >
                                                    {t.label}
                                                </option>
                                            ))}
                                        </select>
                                        <InputError
                                            message={errors.provider_type}
                                        />
                                    </div>
                                ) : providerAccounts.length === 0 ? (
                                    <p className="text-muted-foreground">
                                        Connect a provider account first in{' '}
                                        <Link
                                            className="text-signal underline"
                                            href={`/teams/${currentTeam?.ulid}/providers`}
                                        >
                                            cloud providers
                                        </Link>
                                        .
                                    </p>
                                ) : (
                                    <div className="grid max-w-sm gap-2">
                                        <Label htmlFor="provider_account">
                                            Provider account
                                        </Label>
                                        <select
                                            id="provider_account"
                                            value={data.provider_account}
                                            onChange={(e) =>
                                                setData((d) => ({
                                                    ...d,
                                                    provider_account:
                                                        e.target.value,
                                                    region: '',
                                                    size: '',
                                                }))
                                            }
                                            className="h-9 rounded-md border border-input bg-card px-2"
                                        >
                                            {providerAccounts.map((a) => (
                                                <option
                                                    key={a.ulid}
                                                    value={a.ulid}
                                                >
                                                    {a.name} ({a.typeLabel})
                                                </option>
                                            ))}
                                        </select>
                                        <InputError
                                            message={errors.provider_account}
                                        />
                                    </div>
                                )}

                                <div className="grid max-w-sm gap-2">
                                    <div className="flex items-center justify-between">
                                        <Label htmlFor="region">Region</Label>
                                        {providerType !== '' && (
                                            <button
                                                type="button"
                                                disabled={syncing}
                                                onClick={() => {
                                                    setSyncing(true);
                                                    router.post(
                                                        '/servers/sync-catalog',
                                                        {
                                                            provider_type:
                                                                providerType,
                                                        },
                                                        {
                                                            preserveScroll: true,
                                                            onFinish: () =>
                                                                setSyncing(
                                                                    false,
                                                                ),
                                                        },
                                                    );
                                                }}
                                                className="inline-flex items-center gap-1 text-xs text-muted-foreground hover:text-foreground disabled:opacity-50"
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
                                                region: e.target.value,
                                                size: '',
                                            }))
                                        }
                                        className="h-9 rounded-md border border-input bg-card px-2"
                                        required
                                    >
                                        <option value="" disabled>
                                            {typeCatalog.regions.length === 0
                                                ? 'No regions available — click Refresh regions'
                                                : 'Choose a region'}
                                        </option>
                                        {typeCatalog.regions.map((r) => (
                                            <option key={r.slug} value={r.slug}>
                                                {r.name} ({r.slug})
                                            </option>
                                        ))}
                                    </select>
                                    {catalogErrors[providerType] && (
                                        <InputError
                                            message={`Could not load regions: ${catalogErrors[providerType]}`}
                                        />
                                    )}
                                    <InputError message={errors.region} />
                                </div>

                                {data.region !== '' ? (
                                    <fieldset className="flex flex-col gap-2">
                                        <legend className="mb-2 text-sm font-medium">
                                            Size
                                        </legend>
                                        <table className="w-full border-y text-left">
                                            <thead className="text-muted-foreground">
                                                <tr className="border-b">
                                                    <th className="px-3 py-2">
                                                        <span className="sr-only">
                                                            Choose
                                                        </span>
                                                    </th>
                                                    <th className="px-3 py-2 font-medium">
                                                        Size
                                                    </th>
                                                    <th className="px-3 py-2 font-medium">
                                                        Disk
                                                    </th>
                                                    <th className="px-3 py-2 text-right font-medium">
                                                        Per month
                                                    </th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {sizes.map((s) => (
                                                    <tr
                                                        key={s.slug}
                                                        className="border-b last:border-0"
                                                    >
                                                        <td className="px-3 py-2">
                                                            <input
                                                                type="radio"
                                                                name="size"
                                                                aria-label={
                                                                    s.name
                                                                }
                                                                checked={
                                                                    data.size ===
                                                                    s.slug
                                                                }
                                                                onChange={() =>
                                                                    setData(
                                                                        'size',
                                                                        s.slug,
                                                                    )
                                                                }
                                                                className="accent-[var(--signal)]"
                                                            />
                                                        </td>
                                                        <td className="px-3 py-2">
                                                            {s.name}
                                                        </td>
                                                        <td className="px-3 py-2 text-muted-foreground">
                                                            {s.diskGb} GB
                                                        </td>
                                                        <td className="px-3 py-2 text-right">
                                                            {data.mode ===
                                                            'managed'
                                                                ? s.managedPriceMonthly ===
                                                                  null
                                                                    ? 'Not priced yet'
                                                                    : money(
                                                                          s.managedPriceMonthly,
                                                                          s.currency,
                                                                      )
                                                                : money(
                                                                      s.priceMonthly,
                                                                      s.currency,
                                                                  )}
                                                        </td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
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
                                    </fieldset>
                                ) : null}
                            </>
                        )}

                        <PlanLimitAlert message={billingErrors.plan} />

                        <div>
                            <Button disabled={processing}>
                                {data.mode === 'byo'
                                    ? 'Add server'
                                    : 'Create server'}
                            </Button>
                        </div>
                    </div>
                ) : null}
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
