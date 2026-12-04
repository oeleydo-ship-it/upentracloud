import { Head, Link, router, useForm } from '@inertiajs/react';
import { type FormEvent, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import {
    type ManualSizeCatalog,
    ManualSizesPanel,
} from '@/components/upentra/manual-sizes-panel';
import {
    type ProviderAccount,
    ProviderAccountsPanel,
    type ProviderTypeOption,
} from '@/components/upentra/provider-accounts-panel';

type CatalogItem = {
    type: string;
    label: string;
    regions: number;
    sizes: number;
    lastSyncedAt: string | null;
};

type RegionOption = {
    providerType: string;
    slug: string;
    name: string;
};

const SELECT =
    'h-9 rounded-md border border-input bg-transparent px-3 text-sm shadow-xs focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none';

export default function AdminProviders({
    accounts,
    types,
    defaults = { provider: null, region: null },
    catalog = [],
    regions = [],
    managedEnabled = true,
    manualSizes = [],
}: {
    accounts: ProviderAccount[];
    types: ProviderTypeOption[];
    defaults?: { provider: string | null; region: string | null };
    catalog?: CatalogItem[];
    regions?: RegionOption[];
    managedEnabled?: boolean;
    manualSizes?: ManualSizeCatalog[];
}) {
    const [syncing, setSyncing] = useState(false);
    const defaultsForm = useForm({
        default_provider: defaults.provider ?? '',
        default_region: defaults.region ?? '',
    });

    const filteredRegions = regions.filter(
        (r) => r.providerType === defaultsForm.data.default_provider,
    );

    const saveDefaults = (event: FormEvent) => {
        event.preventDefault();
        defaultsForm.put('/admin/providers/defaults', { preserveScroll: true });
    };

    const syncCatalog = () => {
        setSyncing(true);
        router.post(
            '/admin/providers/sync',
            {},
            {
                preserveScroll: true,
                onFinish: () => setSyncing(false),
            },
        );
    };

    return (
        <>
            <Head title="Platform providers" />
            <div className="flex flex-1 flex-col gap-8 p-6 lg:p-8">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h1 className="text-3xl font-semibold tracking-tight">
                            Platform providers
                        </h1>
                        <p className="mt-1 max-w-prose text-muted-foreground">
                            Managed servers are created in these accounts.
                            Customers never see the credentials.
                        </p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <Button
                            variant="outline"
                            disabled={syncing}
                            onClick={syncCatalog}
                        >
                            {syncing
                                ? 'Syncing…'
                                : 'Refresh regions and prices'}
                        </Button>
                        <Button variant="ghost" asChild>
                            <Link href="/admin/markup">Markup rules</Link>
                        </Button>
                    </div>
                </div>

                {!managedEnabled ? (
                    <div
                        role="alert"
                        className="max-w-4xl rounded-lg border border-caution/50 bg-caution/10 p-4 text-sm"
                    >
                        Managed servers mode is currently disabled in{' '}
                        <Link
                            href="/admin/settings"
                            className="font-medium underline"
                        >
                            Platform settings
                        </Link>
                        .
                    </div>
                ) : null}

                {catalog.length > 0 ? (
                    <section
                        aria-labelledby="catalog-status"
                        className="flex max-w-4xl flex-col gap-3"
                    >
                        <h2
                            id="catalog-status"
                            className="text-base font-semibold"
                        >
                            Synced catalog &amp; pricing
                        </h2>
                        <div className="grid gap-3 sm:grid-cols-3">
                            {catalog.map((item) => (
                                <div
                                    key={item.type}
                                    className="rounded-lg border bg-card p-4"
                                >
                                    <div className="font-medium">
                                        {item.label}
                                    </div>
                                    <div className="mt-1 text-sm text-muted-foreground tabular-nums">
                                        {item.regions} regions · {item.sizes}{' '}
                                        sizes
                                    </div>
                                    <div className="mt-1 text-xs text-muted-foreground">
                                        {item.lastSyncedAt
                                            ? `Synced ${item.lastSyncedAt}`
                                            : 'Not synced yet'}
                                    </div>
                                </div>
                            ))}
                        </div>
                    </section>
                ) : null}

                <section
                    aria-labelledby="provider-defaults"
                    className="flex max-w-4xl flex-col gap-3"
                >
                    <h2
                        id="provider-defaults"
                        className="text-base font-semibold"
                    >
                        Managed server defaults
                    </h2>
                    <form
                        onSubmit={saveDefaults}
                        className="flex flex-wrap items-end gap-4 rounded-lg border bg-card p-5"
                    >
                        <div className="grid gap-1.5">
                            <Label htmlFor="default-provider">
                                Default provider
                            </Label>
                            <select
                                id="default-provider"
                                className={SELECT}
                                value={defaultsForm.data.default_provider}
                                onChange={(e) =>
                                    defaultsForm.setData({
                                        default_provider: e.target.value,
                                        default_region: '',
                                    })
                                }
                            >
                                <option value="">None (customer chooses)</option>
                                {types.map((t) => (
                                    <option key={t.value} value={t.value}>
                                        {t.label}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="default-region">
                                Default region
                            </Label>
                            <select
                                id="default-region"
                                className={SELECT}
                                disabled={!defaultsForm.data.default_provider}
                                value={defaultsForm.data.default_region}
                                onChange={(e) =>
                                    defaultsForm.setData(
                                        'default_region',
                                        e.target.value,
                                    )
                                }
                            >
                                <option value="">None</option>
                                {filteredRegions.map((r) => (
                                    <option key={r.slug} value={r.slug}>
                                        {r.name} ({r.slug})
                                    </option>
                                ))}
                            </select>
                        </div>
                        <Button disabled={defaultsForm.processing}>
                            Save defaults
                        </Button>
                        <div className="w-full">
                            <InputError
                                message={
                                    defaultsForm.errors.default_provider ??
                                    defaultsForm.errors.default_region
                                }
                            />
                        </div>
                    </form>
                </section>

                {manualSizes.map((catalog) => (
                    <ManualSizesPanel key={catalog.type} catalog={catalog} />
                ))}

                <ProviderAccountsPanel
                    accounts={accounts}
                    types={types}
                    baseUrl="/admin/providers"
                    canManage
                    emptyDescription="Connect a platform account to offer managed servers."
                />
            </div>
        </>
    );
}

AdminProviders.layout = {
    breadcrumbs: [{ title: 'Platform providers', href: '/admin/providers' }],
};
