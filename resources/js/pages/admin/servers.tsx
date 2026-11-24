import { Head } from '@inertiajs/react';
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
    monthlyPrice: string | null;
    createdAt: string | null;
};

type Option = { value: string; label: string };

export default function AdminServers({
    servers,
    filters,
    statuses,
    modes,
}: {
    servers: Paged<ServerRow>;
    filters: { q: string | null; status: string | null; mode: string | null };
    statuses: Option[];
    modes: Option[];
}) {
    return (
        <>
            <Head title="Servers" />
            <div className="flex flex-1 flex-col gap-5 p-6 lg:p-8">
                <div>
                    <h1 className="text-3xl font-semibold tracking-tight">
                        Servers
                    </h1>
                    <p className="mt-1 text-muted-foreground">
                        {servers.meta.total.toLocaleString()} servers across
                        every team.
                    </p>
                </div>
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
                        'Price',
                        'Created',
                    ]}
                    minWidth={960}
                >
                    {servers.data.length === 0 ? (
                        <EmptyRow columns={7}>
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
                                <Cell className="tabular-nums">
                                    {server.monthlyPrice
                                        ? `$${server.monthlyPrice}/mo`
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
