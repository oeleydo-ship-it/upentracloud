import { Link, router } from '@inertiajs/react';
import {
    Activity,
    AlertTriangle,
    AppWindow,
    CheckCircle2,
    Database,
    MoreHorizontal,
    RefreshCw,
    Rocket,
    Search,
    Server as ServerIcon,
    Star,
    XCircle,
} from 'lucide-react';
import { type ReactNode, useEffect, useMemo, useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { MetricChart } from '@/components/upentra/metric-chart';
import { useFavorites } from '@/hooks/use-favorites';
import { cn } from '@/lib/utils';
import type { MetricPoint } from '@/types/operate';

export type DashboardSummary = {
    servers: { total: number; online: number; offline: number; other: number };
    applications: {
        total: number;
        running: number;
        deploying: number;
        failed: number;
        stopped: number;
    };
    databases: { total: number; healthy: number; unhealthy: number };
    deployments: { thisMonth: number; succeeded: number; failed: number };
};

export type DashboardHealth = {
    status: 'empty' | 'healthy' | 'degraded' | 'critical';
    issues: Array<{
        severity: 'critical' | 'warning';
        message: string;
        href: string | null;
    }>;
};

export type ResourceState = 'running' | 'stopped' | 'failed' | 'pending';

export type ResourceRow = {
    id: string;
    kind: 'server' | 'app' | 'database';
    ulid: string;
    name: string;
    href: string;
    state: ResourceState;
    statusLabel: string;
    subtitle: string;
    ip: string | null;
    cpuPercent: number | null;
    memoryPercent: number | null;
    createdAt: string | null;
};

export type ActivityItem = {
    id: string;
    kind: 'audit' | 'deployment' | 'server';
    title: string;
    detail: string | null;
    tone: 'success' | 'danger' | 'info' | 'neutral';
    at: string;
    href: string | null;
};

/* ----------------------------------------------------------------- cards */

function Breakdown({
    items,
}: {
    items: Array<{ label: string; value: number; tone: string }>;
}) {
    return (
        <dl className="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-xs">
            {items.map((item) => (
                <div key={item.label} className="flex items-center gap-1.5">
                    <span
                        aria-hidden="true"
                        className={cn('size-1.5 rounded-full', item.tone)}
                    />
                    <dt className="text-muted-foreground">{item.label}</dt>
                    <dd className="font-semibold tabular-nums">{item.value}</dd>
                </div>
            ))}
        </dl>
    );
}

function SummaryCard({
    title,
    icon,
    value,
    caption,
    href,
    children,
}: {
    title: string;
    icon: ReactNode;
    value: number;
    caption: string;
    href: string;
    children: ReactNode;
}) {
    return (
        <Link
            href={href}
            className="group rounded-xl border bg-card p-5 shadow-2xs transition-colors hover:border-primary/40"
        >
            <div className="flex items-center justify-between">
                <span className="text-sm font-medium text-muted-foreground">
                    {title}
                </span>
                <span className="flex size-8 items-center justify-center rounded-lg bg-primary/10 text-primary">
                    {icon}
                </span>
            </div>
            <div className="mt-2 flex items-baseline gap-2">
                <span className="text-3xl font-bold tracking-tight tabular-nums">
                    {value}
                </span>
                <span className="text-xs text-muted-foreground">{caption}</span>
            </div>
            {children}
        </Link>
    );
}

const GREEN = 'bg-emerald-500';
const RED = 'bg-red-500';
const AMBER = 'bg-amber-500';
const BLUE = 'bg-primary';
const GREY = 'bg-slate-400';

export function SummaryCards({ summary }: { summary: DashboardSummary }) {
    return (
        <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <SummaryCard
                title="Servers"
                icon={<ServerIcon className="size-4" />}
                value={summary.servers.total}
                caption="total"
                href="/servers"
            >
                <Breakdown
                    items={[
                        {
                            label: 'Online',
                            value: summary.servers.online,
                            tone: GREEN,
                        },
                        {
                            label: 'Offline',
                            value: summary.servers.offline,
                            tone: RED,
                        },
                        {
                            label: 'Other',
                            value: summary.servers.other,
                            tone: GREY,
                        },
                    ]}
                />
            </SummaryCard>
            <SummaryCard
                title="Applications"
                icon={<AppWindow className="size-4" />}
                value={summary.applications.total}
                caption="total"
                href="/apps"
            >
                <Breakdown
                    items={[
                        {
                            label: 'Running',
                            value: summary.applications.running,
                            tone: GREEN,
                        },
                        {
                            label: 'Deploying',
                            value: summary.applications.deploying,
                            tone: BLUE,
                        },
                        {
                            label: 'Failed',
                            value: summary.applications.failed,
                            tone: RED,
                        },
                        {
                            label: 'Stopped',
                            value: summary.applications.stopped,
                            tone: GREY,
                        },
                    ]}
                />
            </SummaryCard>
            <SummaryCard
                title="Databases"
                icon={<Database className="size-4" />}
                value={summary.databases.total}
                caption="total"
                href="/databases"
            >
                <Breakdown
                    items={[
                        {
                            label: 'Healthy',
                            value: summary.databases.healthy,
                            tone: GREEN,
                        },
                        {
                            label: 'Server down',
                            value: summary.databases.unhealthy,
                            tone: AMBER,
                        },
                    ]}
                />
            </SummaryCard>
            <SummaryCard
                title="Deployments"
                icon={<Rocket className="size-4" />}
                value={summary.deployments.thisMonth}
                caption="this month"
                href="/apps"
            >
                <Breakdown
                    items={[
                        {
                            label: 'Succeeded',
                            value: summary.deployments.succeeded,
                            tone: GREEN,
                        },
                        {
                            label: 'Failed',
                            value: summary.deployments.failed,
                            tone: RED,
                        },
                    ]}
                />
            </SummaryCard>
        </div>
    );
}

/* ---------------------------------------------------------------- health */

const HEALTH_COPY: Record<
    DashboardHealth['status'],
    { label: string; text: string; className: string; icon: ReactNode }
> = {
    empty: {
        label: 'No servers yet',
        text: 'Add a server to start monitoring your infrastructure.',
        className: 'text-muted-foreground',
        icon: <Activity className="size-5" />,
    },
    healthy: {
        label: 'All systems healthy',
        text: 'Every server is online and within limits.',
        className: 'text-emerald-600 dark:text-emerald-400',
        icon: <CheckCircle2 className="size-5" />,
    },
    degraded: {
        label: 'Degraded',
        text: 'Some resources need attention.',
        className: 'text-amber-600 dark:text-amber-400',
        icon: <AlertTriangle className="size-5" />,
    },
    critical: {
        label: 'Critical',
        text: 'At least one server is offline or failed.',
        className: 'text-red-600 dark:text-red-400',
        icon: <XCircle className="size-5" />,
    },
};

export function HealthCard({ health }: { health: DashboardHealth }) {
    const copy = HEALTH_COPY[health.status];

    return (
        <section
            aria-labelledby="health-title"
            className="flex flex-col rounded-xl border bg-card p-5 shadow-2xs"
        >
            <h2 id="health-title" className="text-base font-semibold">
                Infrastructure health
            </h2>
            <div className={cn('mt-3 flex items-center gap-2', copy.className)}>
                {copy.icon}
                <span className="font-semibold">{copy.label}</span>
            </div>
            <p className="mt-1 text-xs text-muted-foreground">{copy.text}</p>
            {health.issues.length > 0 ? (
                <ul className="mt-4 max-h-64 space-y-2 overflow-auto text-sm">
                    {health.issues.map((issue, i) => (
                        <li key={i} className="flex items-start gap-2">
                            <span
                                aria-hidden="true"
                                className={cn(
                                    'mt-1.5 size-2 shrink-0 rounded-full',
                                    issue.severity === 'critical' ? RED : AMBER,
                                )}
                            />
                            {issue.href ? (
                                <Link
                                    href={issue.href}
                                    className="hover:text-primary hover:underline"
                                >
                                    {issue.message}
                                </Link>
                            ) : (
                                <span>{issue.message}</span>
                            )}
                        </li>
                    ))}
                </ul>
            ) : null}
            <p className="mt-auto pt-4 text-[11px] text-muted-foreground">
                Based on server status, the last agent sample (≥90% CPU, memory
                or disk) and each app&apos;s latest deployment.
            </p>
        </section>
    );
}

/* ----------------------------------------------------------- utilization */

type UtilRange = '1h' | '24h' | '7d' | '30d';
type UtilResponse = {
    range: UtilRange;
    servers: number;
    reporting: number;
    points: MetricPoint[];
};

const RANGE_LABELS: Record<UtilRange, string> = {
    '1h': '1h',
    '24h': '24h',
    '7d': '7d',
    '30d': '30d',
};

export function FleetUtilization({ ranges }: { ranges: UtilRange[] }) {
    const [range, setRange] = useState<UtilRange>('24h');
    const [data, setData] = useState<UtilResponse | null>(null);
    const [failed, setFailed] = useState(false);

    useEffect(() => {
        const controller = new AbortController();
        const load = () =>
            fetch(`/dashboard/utilization?range=${range}`, {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            })
                .then((r) => (r.ok ? r.json() : Promise.reject(r)))
                .then((body: UtilResponse) => {
                    setData(body);
                    setFailed(false);
                })
                .catch(() => {
                    if (!controller.signal.aborted) {
                        setFailed(true);
                    }
                });

        setData(null);
        void load();
        const timer =
            range === '1h'
                ? window.setInterval(() => void load(), 30_000)
                : undefined;

        return () => {
            controller.abort();
            window.clearInterval(timer);
        };
    }, [range]);

    const longRange = range === '7d' || range === '30d';
    const points = data?.points ?? [];

    return (
        <section
            aria-labelledby="util-title"
            className="rounded-xl border bg-card p-5 shadow-2xs"
        >
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 id="util-title" className="text-base font-semibold">
                        Resource utilization
                    </h2>
                    <p className="text-xs text-muted-foreground">
                        {data
                            ? `Average across ${data.reporting} of ${data.servers} server${data.servers === 1 ? '' : 's'} with the agent · network is the total`
                            : 'Loading agent metrics…'}
                    </p>
                </div>
                <div
                    role="group"
                    aria-label="Time range"
                    className="flex rounded-md border bg-background p-0.5"
                >
                    {ranges.map((r) => (
                        <button
                            key={r}
                            type="button"
                            aria-pressed={range === r}
                            onClick={() => setRange(r)}
                            className={cn(
                                'rounded px-2.5 py-1 text-xs text-muted-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                                range === r &&
                                    'bg-primary font-medium text-primary-foreground',
                            )}
                        >
                            {RANGE_LABELS[r]}
                        </button>
                    ))}
                </div>
            </div>

            {failed ? (
                <p className="mt-6 text-sm text-destructive">
                    Couldn&apos;t load metrics. They will retry when you change
                    the range.
                </p>
            ) : data && data.reporting === 0 ? (
                <div className="mt-6 rounded-lg border border-dashed p-8 text-center text-sm text-muted-foreground">
                    No agent data yet.{' '}
                    {data.servers === 0
                        ? 'Servers report CPU, memory, disk and network once the Upentra agent is installed.'
                        : 'No server reported metrics in this range.'}
                </div>
            ) : (
                <div className="mt-4 grid gap-4 lg:grid-cols-2">
                    <MetricChart
                        title="CPU"
                        unit="percent"
                        points={points}
                        series={[
                            { key: 'cpu', label: 'Average' },
                            { key: 'cpuMax', label: 'Peak' },
                        ]}
                        longRange={longRange}
                    />
                    <MetricChart
                        title="Memory"
                        unit="percent"
                        points={points}
                        series={[{ key: 'memoryPercent', label: 'Used' }]}
                        longRange={longRange}
                    />
                    <MetricChart
                        title="Disk"
                        unit="percent"
                        points={points}
                        series={[{ key: 'diskPercent', label: 'Used' }]}
                        longRange={longRange}
                    />
                    <MetricChart
                        title="Network"
                        unit="rate"
                        points={points}
                        series={[
                            { key: 'rxBps', label: 'In' },
                            { key: 'txBps', label: 'Out' },
                        ]}
                        longRange={longRange}
                    />
                </div>
            )}
        </section>
    );
}

/* --------------------------------------------------------- resource list */

type Filter =
    | 'all'
    | 'server'
    | 'app'
    | 'database'
    | 'running'
    | 'stopped'
    | 'failed';
type Sort = 'name' | 'status' | 'type' | 'newest';

const FILTERS: Array<{ key: Filter; label: string }> = [
    { key: 'all', label: 'All' },
    { key: 'server', label: 'Servers' },
    { key: 'app', label: 'Apps' },
    { key: 'database', label: 'Databases' },
    { key: 'running', label: 'Running' },
    { key: 'stopped', label: 'Stopped' },
    { key: 'failed', label: 'Failed' },
];

const PAGE_SIZE = 15;
const STATE_ORDER: Record<ResourceState, number> = {
    failed: 0,
    stopped: 1,
    pending: 2,
    running: 3,
};
const STATE_TONE: Record<ResourceState, string> = {
    running: 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-400',
    stopped: 'bg-muted text-muted-foreground',
    failed: 'bg-red-500/15 text-red-700 dark:text-red-400',
    pending: 'bg-primary/10 text-primary',
};
const KIND_ICON = { server: ServerIcon, app: AppWindow, database: Database };
const KIND_LABEL = { server: 'Server', app: 'App', database: 'Database' };

export function ResourceList({ resources }: { resources: ResourceRow[] }) {
    const [filter, setFilter] = useState<Filter>('all');
    const [query, setQuery] = useState('');
    const [sort, setSort] = useState<Sort>('newest');
    const [page, setPage] = useState(1);
    const { isFavorite, toggleFavorite } = useFavorites();

    const counts = useMemo(() => {
        const c: Record<Filter, number> = {
            all: resources.length,
            server: 0,
            app: 0,
            database: 0,
            running: 0,
            stopped: 0,
            failed: 0,
        };
        for (const r of resources) {
            c[r.kind]++;
            if (r.state !== 'pending') {
                c[r.state]++;
            }
        }
        return c;
    }, [resources]);

    const visible = useMemo(() => {
        const q = query.trim().toLowerCase();
        const rows = resources.filter((r) => {
            const matchesFilter =
                filter === 'all' || r.kind === filter || r.state === filter;
            const matchesQuery =
                q === '' ||
                r.name.toLowerCase().includes(q) ||
                r.subtitle.toLowerCase().includes(q) ||
                (r.ip ?? '').includes(q);
            return matchesFilter && matchesQuery;
        });

        return rows.sort((a, b) => {
            // Favorites first, then the chosen order.
            const fav = Number(isFavorite(b.id)) - Number(isFavorite(a.id));
            if (fav !== 0) {
                return fav;
            }
            switch (sort) {
                case 'name':
                    return a.name.localeCompare(b.name);
                case 'status':
                    return (
                        STATE_ORDER[a.state] - STATE_ORDER[b.state] ||
                        a.name.localeCompare(b.name)
                    );
                case 'type':
                    return (
                        a.kind.localeCompare(b.kind) ||
                        a.name.localeCompare(b.name)
                    );
                default:
                    return (b.createdAt ?? '').localeCompare(a.createdAt ?? '');
            }
        });
    }, [resources, filter, query, sort, isFavorite]);

    const lastPage = Math.max(1, Math.ceil(visible.length / PAGE_SIZE));
    const current = Math.min(page, lastPage);
    const pageRows = visible.slice(
        (current - 1) * PAGE_SIZE,
        current * PAGE_SIZE,
    );

    return (
        <section aria-labelledby="resources-title" className="space-y-3">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <h2 id="resources-title" className="text-base font-semibold">
                    Resources
                </h2>
                <div className="flex flex-wrap items-center gap-2">
                    <div className="relative">
                        <Search className="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-muted-foreground" />
                        <Input
                            type="search"
                            value={query}
                            onChange={(e) => {
                                setQuery(e.target.value);
                                setPage(1);
                            }}
                            placeholder="Search name, type or IP"
                            aria-label="Search resources"
                            className="h-8 w-56 pl-8 text-sm"
                        />
                    </div>
                    <label className="flex items-center gap-1.5 text-xs text-muted-foreground">
                        Sort
                        <select
                            value={sort}
                            onChange={(e) => setSort(e.target.value as Sort)}
                            className="h-8 rounded-md border border-input bg-background px-2 text-sm text-foreground"
                        >
                            <option value="newest">Newest</option>
                            <option value="name">Name</option>
                            <option value="status">Status</option>
                            <option value="type">Type</option>
                        </select>
                    </label>
                </div>
            </div>

            <div
                role="group"
                aria-label="Filter resources"
                className="flex flex-wrap gap-1.5"
            >
                {FILTERS.map((f) => (
                    <button
                        key={f.key}
                        type="button"
                        aria-pressed={filter === f.key}
                        onClick={() => {
                            setFilter(f.key);
                            setPage(1);
                        }}
                        className={cn(
                            'rounded-full border px-3 py-1 text-xs font-medium text-muted-foreground transition-colors hover:border-primary/40 hover:text-foreground',
                            filter === f.key &&
                                'border-primary bg-primary text-primary-foreground hover:text-primary-foreground',
                        )}
                    >
                        {f.label}
                        <span className="ml-1.5 tabular-nums opacity-75">
                            {counts[f.key]}
                        </span>
                    </button>
                ))}
            </div>

            {pageRows.length === 0 ? (
                <div className="rounded-xl border border-dashed p-8 text-center text-sm text-muted-foreground">
                    {resources.length === 0
                        ? 'No resources in this project yet. Create one below.'
                        : 'No resources match these filters.'}
                </div>
            ) : (
                <ul className="divide-y overflow-hidden rounded-xl border bg-card shadow-2xs">
                    {pageRows.map((r) => {
                        const Icon = KIND_ICON[r.kind];
                        const starred = isFavorite(r.id);
                        return (
                            <li
                                key={r.id}
                                className="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3 hover:bg-muted/30"
                            >
                                <div className="flex min-w-[220px] flex-1 items-center gap-3">
                                    <Icon className="size-5 shrink-0 text-primary" />
                                    <div className="min-w-0">
                                        <Link
                                            href={r.href}
                                            className="font-semibold text-primary hover:underline"
                                        >
                                            {r.name}
                                        </Link>
                                        <div className="truncate text-xs text-muted-foreground">
                                            {KIND_LABEL[r.kind]}
                                            {r.subtitle
                                                ? ` · ${r.subtitle}`
                                                : ''}
                                        </div>
                                    </div>
                                </div>

                                <div className="flex items-center gap-4 text-xs">
                                    {r.cpuPercent !== null ? (
                                        <span className="text-muted-foreground tabular-nums">
                                            CPU {Math.round(r.cpuPercent)}%
                                            {r.memoryPercent !== null
                                                ? ` · RAM ${Math.round(r.memoryPercent)}%`
                                                : ''}
                                        </span>
                                    ) : null}
                                    {r.ip ? (
                                        <span className="hidden font-mono md:inline">
                                            {r.ip}
                                        </span>
                                    ) : null}
                                    <span
                                        className={cn(
                                            'inline-flex rounded-full px-2.5 py-0.5 font-medium',
                                            STATE_TONE[r.state],
                                        )}
                                    >
                                        {r.statusLabel}
                                    </span>
                                </div>

                                <div className="flex items-center gap-1">
                                    <button
                                        type="button"
                                        onClick={() =>
                                            toggleFavorite({
                                                id: r.id,
                                                title: r.name,
                                                href: r.href,
                                                kind: r.kind,
                                            })
                                        }
                                        className="rounded-md p-1.5 text-muted-foreground hover:bg-muted hover:text-amber-500"
                                        aria-label={
                                            starred
                                                ? `Remove ${r.name} from favorites`
                                                : `Add ${r.name} to favorites`
                                        }
                                        aria-pressed={starred}
                                    >
                                        <Star
                                            className={cn(
                                                'size-4',
                                                starred &&
                                                    'fill-amber-400 text-amber-400',
                                            )}
                                        />
                                    </button>
                                    <DropdownMenu>
                                        <DropdownMenuTrigger asChild>
                                            <Button
                                                variant="ghost"
                                                size="icon"
                                                className="size-8"
                                                aria-label={`Actions for ${r.name}`}
                                            >
                                                <MoreHorizontal className="size-4" />
                                            </Button>
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent align="end">
                                            <DropdownMenuItem asChild>
                                                <Link href={r.href}>Open</Link>
                                            </DropdownMenuItem>
                                            {r.kind === 'server' ? (
                                                <>
                                                    <DropdownMenuItem asChild>
                                                        <Link
                                                            href={`${r.href}?tab=insights`}
                                                        >
                                                            Monitoring
                                                        </Link>
                                                    </DropdownMenuItem>
                                                    <DropdownMenuItem asChild>
                                                        <Link
                                                            href={`${r.href}?tab=backups`}
                                                        >
                                                            Backups &amp;
                                                            snapshots
                                                        </Link>
                                                    </DropdownMenuItem>
                                                    {r.state === 'running' ? (
                                                        <>
                                                            <DropdownMenuSeparator />
                                                            <DropdownMenuItem
                                                                onClick={() => {
                                                                    if (
                                                                        window.confirm(
                                                                            `Reboot ${r.name}?`,
                                                                        )
                                                                    ) {
                                                                        router.post(
                                                                            `/servers/${r.ulid}/reboot`,
                                                                        );
                                                                    }
                                                                }}
                                                            >
                                                                <RefreshCw className="mr-2 size-3.5" />
                                                                Reboot
                                                            </DropdownMenuItem>
                                                        </>
                                                    ) : null}
                                                </>
                                            ) : null}
                                            {r.kind === 'app' ? (
                                                <DropdownMenuItem asChild>
                                                    <Link
                                                        href={`${r.href}?tab=deployments`}
                                                    >
                                                        Deployments
                                                    </Link>
                                                </DropdownMenuItem>
                                            ) : null}
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                </div>
                            </li>
                        );
                    })}
                </ul>
            )}

            {lastPage > 1 ? (
                <nav
                    aria-label="Resource pages"
                    className="flex items-center justify-between text-xs text-muted-foreground"
                >
                    <span>
                        {(current - 1) * PAGE_SIZE + 1}–
                        {Math.min(current * PAGE_SIZE, visible.length)} of{' '}
                        {visible.length}
                    </span>
                    <div className="flex gap-2">
                        <Button
                            variant="outline"
                            size="sm"
                            disabled={current <= 1}
                            onClick={() => setPage(current - 1)}
                        >
                            Previous
                        </Button>
                        <Button
                            variant="outline"
                            size="sm"
                            disabled={current >= lastPage}
                            onClick={() => setPage(current + 1)}
                        >
                            Next
                        </Button>
                    </div>
                </nav>
            ) : null}
        </section>
    );
}

/* ------------------------------------------------------------- activity */

const TONE_DOT: Record<ActivityItem['tone'], string> = {
    success: GREEN,
    danger: RED,
    info: BLUE,
    neutral: GREY,
};

function relativeTime(iso: string): string {
    const seconds = Math.round((Date.now() - new Date(iso).getTime()) / 1000);
    const rtf = new Intl.RelativeTimeFormat(undefined, { numeric: 'auto' });
    const steps: Array<[number, Intl.RelativeTimeFormatUnit]> = [
        [60, 'second'],
        [60, 'minute'],
        [24, 'hour'],
        [30, 'day'],
        [12, 'month'],
    ];
    let value = seconds;
    for (const [size, unit] of steps) {
        if (Math.abs(value) < size) {
            return rtf.format(-value, unit);
        }
        value = Math.round(value / size);
    }
    return rtf.format(-value, 'year');
}

export function ActivityFeed({
    items,
    auditHref,
}: {
    items: ActivityItem[];
    auditHref: string | null;
}) {
    return (
        <section
            aria-labelledby="activity-title"
            className="rounded-xl border bg-card p-5 shadow-2xs"
        >
            <div className="flex items-center justify-between">
                <h2 id="activity-title" className="text-base font-semibold">
                    Recent activity
                </h2>
                {auditHref ? (
                    <Link
                        href={auditHref}
                        className="text-xs font-medium text-primary hover:underline"
                    >
                        Full audit log →
                    </Link>
                ) : null}
            </div>
            {items.length === 0 ? (
                <p className="mt-3 text-xs text-muted-foreground">
                    No activity recorded yet.
                </p>
            ) : (
                <ol className="mt-4 space-y-3">
                    {items.map((item) => {
                        const body = (
                            <>
                                <span className="block text-sm font-medium">
                                    {item.title}
                                </span>
                                {item.detail ? (
                                    <span className="block truncate text-xs text-muted-foreground">
                                        {item.detail}
                                    </span>
                                ) : null}
                            </>
                        );
                        return (
                            <li key={item.id} className="flex gap-3">
                                <span
                                    aria-hidden="true"
                                    className={cn(
                                        'mt-1.5 size-2 shrink-0 rounded-full',
                                        TONE_DOT[item.tone],
                                    )}
                                />
                                <div className="min-w-0 flex-1">
                                    {item.href ? (
                                        <Link
                                            href={item.href}
                                            className="hover:text-primary hover:underline"
                                        >
                                            {body}
                                        </Link>
                                    ) : (
                                        body
                                    )}
                                </div>
                                <time
                                    dateTime={item.at}
                                    title={new Date(item.at).toLocaleString()}
                                    className="shrink-0 text-xs text-muted-foreground"
                                >
                                    {relativeTime(item.at)}
                                </time>
                            </li>
                        );
                    })}
                </ol>
            )}
        </section>
    );
}
