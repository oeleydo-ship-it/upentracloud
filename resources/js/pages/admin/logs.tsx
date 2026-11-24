import { Head, Link } from '@inertiajs/react';
import {
    AdminFilters,
    AdminTable,
    Cell,
    EmptyRow,
    formatDateTime,
    Row,
} from '@/components/upentra/admin-table';
import { Pager } from '@/components/upentra/pager';
import type { Paged } from '@/components/upentra/pager';
import { cn } from '@/lib/utils';

type AuditRow = {
    id: number;
    action: string;
    team: string | null;
    teamUlid: string | null;
    user: string | null;
    subject: string | null;
    changes: Record<string, unknown> | null;
    ip: string | null;
    at: string;
};

type SecurityRow = {
    id: number;
    type: string;
    user: string | null;
    ip: string | null;
    userAgent: string | null;
    meta: Record<string, unknown> | null;
    at: string;
};

type Filters = { tab: string; q: string | null; team: string | null };

function Details({ value }: { value: Record<string, unknown> | null }) {
    if (value === null || Object.keys(value).length === 0) {
        return <span className="text-muted-foreground">—</span>;
    }

    return (
        <details>
            <summary className="cursor-pointer text-xs text-muted-foreground">
                {Object.keys(value).join(', ')}
            </summary>
            <pre className="mt-1 max-w-md overflow-x-auto rounded-md bg-muted p-2 text-xs">
                {JSON.stringify(value, null, 2)}
            </pre>
        </details>
    );
}

function AuditTable({ rows }: { rows: AuditRow[] }) {
    return (
        <AdminTable
            columns={['Action', 'Who', 'Team', 'Subject', 'Changes', 'When']}
            minWidth={960}
        >
            {rows.length === 0 ? (
                <EmptyRow columns={6}>No audit entries match.</EmptyRow>
            ) : (
                rows.map((row) => (
                    <Row key={row.id}>
                        <Cell className="font-mono text-xs">{row.action}</Cell>
                        <Cell>
                            {row.user ?? 'Upentra'}
                            {row.ip ? (
                                <div className="font-mono text-xs text-muted-foreground">
                                    {row.ip}
                                </div>
                            ) : null}
                        </Cell>
                        <Cell>
                            {row.teamUlid ? (
                                <Link
                                    href={`/admin/logs?team=${row.teamUlid}`}
                                    className="hover:underline"
                                >
                                    {row.team}
                                </Link>
                            ) : (
                                <span className="text-muted-foreground">
                                    Platform
                                </span>
                            )}
                        </Cell>
                        <Cell className="text-xs text-muted-foreground">
                            {row.subject ?? '—'}
                        </Cell>
                        <Cell>
                            <Details value={row.changes} />
                        </Cell>
                        <Cell className="whitespace-nowrap text-muted-foreground">
                            {formatDateTime(row.at)}
                        </Cell>
                    </Row>
                ))
            )}
        </AdminTable>
    );
}

function SecurityTable({ rows }: { rows: SecurityRow[] }) {
    return (
        <AdminTable
            columns={['Event', 'Account', 'IP address', 'Details', 'When']}
            minWidth={860}
        >
            {rows.length === 0 ? (
                <EmptyRow columns={5}>No security events match.</EmptyRow>
            ) : (
                rows.map((row) => (
                    <Row key={row.id}>
                        <Cell className="font-mono text-xs">{row.type}</Cell>
                        <Cell>
                            {row.user ?? (
                                <span className="text-muted-foreground">
                                    No account
                                </span>
                            )}
                        </Cell>
                        <Cell>
                            <span className="font-mono text-xs">
                                {row.ip ?? '—'}
                            </span>
                            {row.userAgent ? (
                                <div
                                    className="max-w-56 truncate text-xs text-muted-foreground"
                                    title={row.userAgent}
                                >
                                    {row.userAgent}
                                </div>
                            ) : null}
                        </Cell>
                        <Cell>
                            <Details value={row.meta} />
                        </Cell>
                        <Cell className="whitespace-nowrap text-muted-foreground">
                            {formatDateTime(row.at)}
                        </Cell>
                    </Row>
                ))
            )}
        </AdminTable>
    );
}

export default function AdminLogs({
    tab,
    rows,
    filters,
}: {
    tab: 'audit' | 'security';
    rows: Paged<AuditRow> | Paged<SecurityRow>;
    filters: Filters;
}) {
    const tabs = [
        { value: 'audit', label: 'Audit log', href: '/admin/logs' },
        {
            value: 'security',
            label: 'Security events',
            href: '/admin/logs?tab=security',
        },
    ];

    return (
        <>
            <Head title="Logs" />
            <div className="flex flex-1 flex-col gap-5 p-6 lg:p-8">
                <div>
                    <h1 className="text-3xl font-semibold tracking-tight">
                        Logs
                    </h1>
                    <p className="mt-1 max-w-prose text-muted-foreground">
                        Every change made in Upentra, and every sign-in and
                        security change, across all teams. Secret values are
                        redacted when recorded.
                    </p>
                </div>
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <nav aria-label="Log" className="flex gap-1">
                        {tabs.map((item) => (
                            <Link
                                key={item.value}
                                href={item.href}
                                aria-current={
                                    tab === item.value ? 'page' : undefined
                                }
                                className={cn(
                                    'rounded-md px-3 py-1.5 text-sm',
                                    tab === item.value
                                        ? 'bg-accent font-medium'
                                        : 'text-muted-foreground hover:text-foreground',
                                )}
                            >
                                {item.label}
                            </Link>
                        ))}
                    </nav>
                    <AdminFilters
                        filters={filters}
                        placeholder={
                            tab === 'audit'
                                ? 'Action (billing.) or email'
                                : 'Event (login.) or email'
                        }
                    />
                </div>
                {filters.team ? (
                    <p className="text-sm">
                        Showing one team.{' '}
                        <Link
                            href="/admin/logs"
                            className="font-medium hover:underline"
                        >
                            Show all teams
                        </Link>
                    </p>
                ) : null}
                {tab === 'audit' ? (
                    <AuditTable rows={rows.data as AuditRow[]} />
                ) : (
                    <SecurityTable rows={rows.data as SecurityRow[]} />
                )}
                <Pager meta={rows.meta} />
            </div>
        </>
    );
}

AdminLogs.layout = {
    breadcrumbs: [
        { title: 'Super admin', href: '/admin' },
        { title: 'Logs', href: '/admin/logs' },
    ],
};
