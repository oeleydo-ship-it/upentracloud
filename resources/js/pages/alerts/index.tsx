import { Head, Link, router } from '@inertiajs/react';
import { BellRing } from 'lucide-react';
import { Button } from '@/components/ui/button';
import {
    AlertStatusBadge,
    SeverityBadge,
    timeAgo,
} from '@/components/upentra/alert-badges';
import { Pager, type Paged } from '@/components/upentra/pager';
import { cn } from '@/lib/utils';
import type { AlertRow, AlertSeverity } from '@/types/alerts';

type StatusFilter = 'active' | 'open' | 'acknowledged' | 'resolved' | 'all';

const STATUS_TABS: Array<{ key: StatusFilter; label: string }> = [
    { key: 'active', label: 'Active' },
    { key: 'open', label: 'Open' },
    { key: 'acknowledged', label: 'Acknowledged' },
    { key: 'resolved', label: 'Resolved' },
    { key: 'all', label: 'All' },
];

export default function AlertsIndex({
    alerts,
    filters,
    counts,
    canManage,
}: {
    alerts: Paged<AlertRow>;
    filters: { status: StatusFilter; severity: AlertSeverity | null };
    counts: { open: number; acknowledged: number; resolved: number };
    canManage: boolean;
}) {
    const visit = (next: Partial<typeof filters>) => {
        const params = { ...filters, ...next };
        router.get(
            '/alerts',
            {
                status: params.status,
                ...(params.severity ? { severity: params.severity } : {}),
            },
            { preserveScroll: true, preserveState: true },
        );
    };

    const act = (alert: AlertRow, action: 'acknowledge' | 'resolve') =>
        router.post(
            `/alerts/${alert.ulid}/${action}`,
            {},
            { preserveScroll: true },
        );

    const tabCount: Partial<Record<StatusFilter, number>> = {
        active: counts.open + counts.acknowledged,
        open: counts.open,
        acknowledged: counts.acknowledged,
        resolved: counts.resolved,
    };

    return (
        <>
            <Head title="Alerts" />
            <div className="mx-auto flex w-full max-w-[1200px] flex-1 flex-col gap-6 p-6 lg:p-10">
                <header className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight">
                            Alerts
                        </h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Threshold alerts from server metrics and servers
                            that stopped reporting. Set thresholds on each
                            server&apos;s Insights tab.
                        </p>
                    </div>
                    <label className="flex items-center gap-2 text-sm text-muted-foreground">
                        Severity
                        <select
                            value={filters.severity ?? ''}
                            onChange={(e) =>
                                visit({
                                    severity:
                                        (e.target.value as AlertSeverity) ||
                                        null,
                                })
                            }
                            className="h-9 rounded-md border border-input bg-background px-2 text-sm text-foreground"
                        >
                            <option value="">All</option>
                            <option value="critical">Critical</option>
                            <option value="warning">Warning</option>
                        </select>
                    </label>
                </header>

                <div
                    role="tablist"
                    aria-label="Alert status"
                    className="flex gap-2 border-b"
                >
                    {STATUS_TABS.map((t) => (
                        <button
                            key={t.key}
                            type="button"
                            role="tab"
                            aria-selected={filters.status === t.key}
                            onClick={() => visit({ status: t.key })}
                            className={cn(
                                '-mb-px border-b-2 border-transparent px-3 py-2.5 text-sm font-medium text-muted-foreground hover:text-foreground',
                                filters.status === t.key &&
                                    'border-primary text-primary',
                            )}
                        >
                            {t.label}
                            {tabCount[t.key] !== undefined ? (
                                <span className="ml-1.5 tabular-nums opacity-75">
                                    {tabCount[t.key]}
                                </span>
                            ) : null}
                        </button>
                    ))}
                </div>

                {alerts.data.length === 0 ? (
                    <div className="flex flex-col items-center gap-2 rounded-xl border border-dashed p-10 text-center">
                        <BellRing className="size-6 text-muted-foreground" />
                        <p className="text-sm font-medium">No alerts here</p>
                        <p className="max-w-md text-xs text-muted-foreground">
                            Alerts appear when a server goes offline or a metric
                            stays above one of your thresholds.
                        </p>
                    </div>
                ) : (
                    <ul className="divide-y overflow-hidden rounded-xl border bg-card shadow-2xs">
                        {alerts.data.map((alert) => (
                            <li
                                key={alert.ulid}
                                className="flex flex-wrap items-start gap-x-4 gap-y-2 px-4 py-3.5"
                            >
                                <div className="min-w-[260px] flex-1">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <SeverityBadge
                                            severity={alert.severity}
                                        />
                                        <AlertStatusBadge
                                            status={alert.status}
                                        />
                                        <span className="font-semibold">
                                            {alert.title}
                                        </span>
                                    </div>
                                    {alert.message ? (
                                        <p className="mt-1 text-xs text-muted-foreground">
                                            {alert.message}
                                        </p>
                                    ) : null}
                                    <p className="mt-1 text-xs text-muted-foreground">
                                        <Link
                                            href={`/servers/${alert.server.ulid}?tab=insights`}
                                            className="font-medium text-primary hover:underline"
                                        >
                                            {alert.server.name}
                                        </Link>
                                        {' · opened '}
                                        <time
                                            dateTime={alert.openedAt}
                                            title={new Date(
                                                alert.openedAt,
                                            ).toLocaleString()}
                                        >
                                            {timeAgo(alert.openedAt)}
                                        </time>
                                        {alert.occurrences > 1
                                            ? ` · seen ${alert.occurrences} times`
                                            : ''}
                                        {alert.acknowledgedBy
                                            ? ` · acknowledged by ${alert.acknowledgedBy}`
                                            : ''}
                                        {alert.resolvedAt
                                            ? ` · resolved ${timeAgo(alert.resolvedAt)} (${alert.resolvedBy})`
                                            : ''}
                                    </p>
                                </div>
                                {canManage && alert.status !== 'resolved' ? (
                                    <div className="flex gap-2">
                                        {alert.status === 'open' ? (
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                onClick={() =>
                                                    act(alert, 'acknowledge')
                                                }
                                            >
                                                Acknowledge
                                            </Button>
                                        ) : null}
                                        <Button
                                            size="sm"
                                            onClick={() =>
                                                act(alert, 'resolve')
                                            }
                                        >
                                            Resolve
                                        </Button>
                                    </div>
                                ) : null}
                            </li>
                        ))}
                    </ul>
                )}

                <Pager meta={alerts.meta} />
            </div>
        </>
    );
}

AlertsIndex.layout = {
    breadcrumbs: [{ title: 'Alerts', href: '/alerts' }],
};
