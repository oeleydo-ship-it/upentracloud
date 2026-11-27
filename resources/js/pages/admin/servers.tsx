import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    AdminFilters,
    AdminTable,
    Cell,
    EmptyRow,
    FilterSelect,
    formatDate,
    Row,
} from '@/components/upentra/admin-table';
import { Pager } from '@/components/upentra/pager';
import type { Paged } from '@/components/upentra/pager';
import { ServerStatusDot } from '@/components/upentra/server-status';
import type { ServerStatus } from '@/types/servers';

type ServerRow = {
    ulid: string;
    name: string;
    team: { ulid: string | null; name: string | null };
    owner: string | null;
    mode: string;
    modeLabel: string;
    provider: string | null;
    region: string | null;
    size: string | null;
    ip: string | null;
    status: ServerStatus;
    statusLabel: string;
    monthlyCost: string | null;
    monthlyPrice: string | null;
    margin: string | null;
    marginPercent: string | null;
    createdAt: string | null;
};

type ManagedOverview = {
    count: number;
    totalCost: string;
    totalPrice: string;
    totalMargin: string;
    marginPercent: string;
    lastCatalogSync: string | null;
    hasGlobalMarkup: boolean;
    platformProvidersCount: number;
};

type Option = { value: string; label: string };

export default function AdminServers({
    servers,
    managedOverview,
    filters,
    statuses,
    modes,
}: {
    servers: Paged<ServerRow>;
    managedOverview?: ManagedOverview;
    filters: { q: string | null; status: string | null; mode: string | null };
    statuses: Option[];
    modes: Option[];
}) {
    const [syncing, setSyncing] = useState(false);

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
            <Head title="Servers" />
            <div className="flex flex-1 flex-col gap-6 p-6 lg:p-8">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h1 className="text-3xl font-semibold tracking-tight">
                            Servers
                        </h1>
                        <p className="mt-1 text-muted-foreground">
                            {servers.meta.total.toLocaleString()} servers across
                            every team.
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
                                : 'Sync catalog & pricing'}
                        </Button>
                        <Button variant="ghost" asChild>
                            <Link href="/admin/markup">Markup rules</Link>
                        </Button>
                        <Button variant="ghost" asChild>
                            <Link href="/admin/providers">Providers</Link>
                        </Button>
                    </div>
                </div>

                {managedOverview ? (
                    <section
                        aria-labelledby="managed-overview"
                        className="flex flex-col gap-3 rounded-lg border bg-card p-5"
                    >
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div>
                                <h2
                                    id="managed-overview"
                                    className="text-base font-semibold"
                                >
                                    Platform-managed servers overview
                                </h2>
                                <p className="text-xs text-muted-foreground">
                                    Monthly base cost, customer markup price,
                                    and gross margin across active managed
                                    servers.
                                </p>
                            </div>
                            <Button
                                size="sm"
                                variant={
                                    filters.mode === 'managed'
                                        ? 'default'
                                        : 'outline'
                                }
                                onClick={() =>
                                    router.get(
                                        '/admin/servers',
                                        {
                                            ...filters,
                                            mode:
                                                filters.mode === 'managed'
                                                    ? undefined
                                                    : 'managed',
                                        },
                                        {
                                            preserveState: true,
                                            preserveScroll: true,
                                        },
                                    )
                                }
                            >
                                {filters.mode === 'managed'
                                    ? 'Showing managed only'
                                    : 'Filter managed only'}
                            </Button>
                        </div>
                        <dl className="grid gap-4 sm:grid-cols-4">
                            <div className="rounded-md border bg-background p-3">
                                <dt className="text-xs text-muted-foreground">
                                    Managed servers
                                </dt>
                                <dd className="mt-1 text-xl font-semibold tabular-nums">
                                    {managedOverview.count}
                                </dd>
                            </div>
                            <div className="rounded-md border bg-background p-3">
                                <dt className="text-xs text-muted-foreground">
                                    Provider base cost
                                </dt>
                                <dd className="mt-1 text-xl font-semibold tabular-nums">
                                    ${managedOverview.totalCost}/mo
                                </dd>
                            </div>
                            <div className="rounded-md border bg-background p-3">
                                <dt className="text-xs text-muted-foreground">
                                    Customer markup price
                                </dt>
                                <dd className="mt-1 text-xl font-semibold tabular-nums">
                                    ${managedOverview.totalPrice}/mo
                                </dd>
                            </div>
                            <div className="rounded-md border bg-background p-3">
                                <dt className="text-xs text-muted-foreground">
                                    Gross margin
                                </dt>
                                <dd className="mt-1 text-xl font-semibold tabular-nums">
                                    +${managedOverview.totalMargin}/mo
                                    <span className="ml-1.5 text-xs font-normal text-muted-foreground">
                                        ({managedOverview.marginPercent}%)
                                    </span>
                                </dd>
                            </div>
                        </dl>
                    </section>
                ) : null}
                <AdminFilters
                    filters={filters}
                    placeholder="Server, IP address or team"
                >
                    {(set) => (
                        <>
                            <FilterSelect
                                label="Status"
                                value={filters.status}
                                options={statuses}
                                allLabel="Any status"
                                onChange={(v) => set('status', v)}
                            />
                            <FilterSelect
                                label="Mode"
                                value={filters.mode}
                                options={modes}
                                allLabel="Any mode"
                                onChange={(v) => set('mode', v)}
                            />
                        </>
                    )}
                </AdminFilters>
                <AdminTable
                    columns={[
                        'Server',
                        'Team',
                        'Status',
                        'Where',
                        'IP address',
                        'Provider cost',
                        'Customer price',
                        'Margin',
                        'Created',
                    ]}
                    minWidth={1080}
                >
                    {servers.data.length === 0 ? (
                        <EmptyRow columns={9}>
                            No servers match these filters.
                        </EmptyRow>
                    ) : (
                        servers.data.map((server) => (
                            <Row key={server.ulid}>
                                <Cell>
                                    <div className="font-medium">
                                        {server.name}
                                    </div>
                                    <div className="text-xs text-muted-foreground">
                                        {server.modeLabel}
                                    </div>
                                </Cell>
                                <Cell>
                                    <div>{server.team.name ?? '—'}</div>
                                    <div className="text-xs text-muted-foreground">
                                        {server.owner}
                                    </div>
                                </Cell>
                                <Cell>
                                    <ServerStatusDot
                                        status={server.status}
                                        label={server.statusLabel}
                                    />
                                </Cell>
                                <Cell className="text-muted-foreground">
                                    {server.provider
                                        ? `${server.provider}, ${server.region ?? '—'}, ${server.size ?? '—'}`
                                        : 'Their own server'}
                                </Cell>
                                <Cell className="font-mono text-xs">
                                    {server.ip ?? '—'}
                                </Cell>
                                <Cell className="tabular-nums text-muted-foreground">
                                    {server.monthlyCost
                                        ? `$${server.monthlyCost}/mo`
                                        : '—'}
                                </Cell>
                                <Cell className="tabular-nums">
                                    {server.monthlyPrice
                                        ? `$${server.monthlyPrice}/mo`
                                        : '—'}
                                </Cell>
                                <Cell className="tabular-nums text-muted-foreground">
                                    {server.margin !== null
                                        ? `+$${server.margin}/mo (${server.marginPercent}%)`
                                        : '—'}
                                </Cell>
                                <Cell className="text-muted-foreground">
                                    {formatDate(server.createdAt)}
                                </Cell>
                            </Row>
                        ))
                    )}
                </AdminTable>
                <Pager meta={servers.meta} />
            </div>
        </>
    );
}

AdminServers.layout = {
    breadcrumbs: [
        { title: 'Super admin', href: '/admin' },
        { title: 'Servers', href: '/admin/servers' },
    ],
};
