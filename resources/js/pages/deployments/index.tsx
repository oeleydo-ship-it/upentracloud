import { Head, Link, router } from '@inertiajs/react';
import { FileText, RotateCcw, Search, Square, Undo2 } from 'lucide-react';
import { type FormEvent, useEffect, useState } from 'react';
import {
    Bar,
    BarChart,
    CartesianGrid,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { timeAgo } from '@/components/upentra/alert-badges';
import { DeploymentLog } from '@/components/upentra/deployment-log';
import { DeploymentStatusDot } from '@/components/upentra/deployment-status';
import { Pager, type Paged } from '@/components/upentra/pager';
import type { DeploymentStageRow, DeploymentState } from '@/types/apps';

type Row = {
    ulid: string;
    status: DeploymentState;
    statusLabel: string;
    trigger: string;
    branch: string;
    commitSha: string | null;
    commitMessage: string | null;
    failureReason: string | null;
    triggeredBy: string | null;
    isRollback: boolean;
    createdAt: string | null;
    startedAt: string | null;
    finishedAt: string | null;
    durationSeconds: number | null;
    cancelRequested: boolean;
    canCancel: boolean;
    app: { ulid: string; name: string; server: string };
};

type Stats = {
    total: number;
    succeeded: number;
    failed: number;
    cancelled: number;
    inProgress: number;
    successRate: number | null;
    avgDurationSeconds: number | null;
    maxDurationSeconds: number | null;
    daily: Array<{
        date: string;
        succeeded: number;
        failed: number;
        other: number;
    }>;
};

type Outcome = 'all' | 'succeeded' | 'failed' | 'cancelled' | 'in_progress';

const OUTCOMES: Array<{ key: Outcome; label: string }> = [
    { key: 'all', label: 'All' },
    { key: 'succeeded', label: 'Succeeded' },
    { key: 'failed', label: 'Failed' },
    { key: 'cancelled', label: 'Cancelled' },
    { key: 'in_progress', label: 'In progress' },
];

const FINISHED: DeploymentState[] = ['completed', 'failed', 'cancelled'];

function duration(seconds: number | null): string {
    if (seconds === null) {
        return '—';
    }
    const m = Math.floor(seconds / 60);
    const s = seconds % 60;
    return m > 0 ? `${m}m ${s}s` : `${s}s`;
}

function Stat({
    label,
    value,
    hint,
}: {
    label: string;
    value: string;
    hint?: string;
}) {
    return (
        <div className="rounded-xl border bg-card p-4 shadow-2xs">
            <div className="text-xs text-muted-foreground">{label}</div>
            <div className="mt-1 text-2xl font-bold tracking-tight tabular-nums">
                {value}
            </div>
            {hint ? (
                <div className="mt-0.5 text-xs text-muted-foreground">
                    {hint}
                </div>
            ) : null}
        </div>
    );
}

/** The log of one deployment, refreshed every 3 s until it finishes. */
function LogDialog({ row, onClose }: { row: Row | null; onClose: () => void }) {
    const [stages, setStages] = useState<DeploymentStageRow[] | null>(null);
    const [status, setStatus] = useState<DeploymentState | null>(null);
    const [failure, setFailure] = useState<string | null>(null);

    useEffect(() => {
        if (!row) {
            return;
        }
        let stop = false;
        let timer: number | undefined;
        const load = () =>
            fetch(`/apps/${row.app.ulid}/deployments/${row.ulid}`, {
                headers: { Accept: 'application/json' },
            })
                .then((r) => (r.ok ? r.json() : Promise.reject(r)))
                .then(
                    (body: {
                        deployment: {
                            status: DeploymentState;
                            failureReason: string | null;
                            stages: DeploymentStageRow[];
                        };
                    }) => {
                        if (stop) {
                            return;
                        }
                        setStages(body.deployment.stages);
                        setStatus(body.deployment.status);
                        setFailure(body.deployment.failureReason);
                        if (!FINISHED.includes(body.deployment.status)) {
                            timer = window.setTimeout(load, 3000);
                        }
                    },
                )
                .catch(() => undefined);

        setStages(null);
        void load();

        return () => {
            stop = true;
            window.clearTimeout(timer);
        };
    }, [row]);

    return (
        <Dialog open={row !== null} onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-4xl">
                <DialogHeader>
                    <DialogTitle>
                        {row?.app.name} · {row?.branch}
                        {row?.commitSha
                            ? ` @ ${row.commitSha.slice(0, 7)}`
                            : ''}
                    </DialogTitle>
                    <DialogDescription>
                        {status ? (
                            <DeploymentStatusDot status={status} />
                        ) : (
                            'Loading…'
                        )}
                    </DialogDescription>
                </DialogHeader>
                {failure ? (
                    <p className="rounded-md border border-destructive/30 bg-destructive/5 p-3 text-sm text-destructive">
                        {failure}
                    </p>
                ) : null}
                {stages && stages.length > 0 && row ? (
                    <DeploymentLog
                        stages={stages}
                        live={{}}
                        downloadHref={`/apps/${row.app.ulid}/deployments/${row.ulid}/log`}
                    />
                ) : stages ? (
                    <p className="text-sm text-muted-foreground">
                        No steps have run yet.
                    </p>
                ) : null}
            </DialogContent>
        </Dialog>
    );
}

export default function DeploymentsIndex({
    deployments,
    stats,
    apps,
    filters,
    canDeploy,
}: {
    deployments: Paged<Row>;
    stats: Stats;
    apps: Array<{ ulid: string; name: string }>;
    filters: { outcome: Outcome; app: string | null; q: string };
    canDeploy: boolean;
}) {
    const [query, setQuery] = useState(filters.q);
    const [logRow, setLogRow] = useState<Row | null>(null);
    const [error, setError] = useState<string | null>(null);
    const busy = deployments.data.some((d) => !FINISHED.includes(d.status));

    useEffect(() => {
        if (!busy) {
            return;
        }
        const timer = window.setInterval(
            () => router.reload({ only: ['deployments', 'stats'] }),
            5000,
        );
        return () => window.clearInterval(timer);
    }, [busy]);

    const visit = (next: Partial<typeof filters>) => {
        const f = { ...filters, ...next };
        router.get(
            '/deployments',
            {
                ...(f.outcome !== 'all' ? { outcome: f.outcome } : {}),
                ...(f.app ? { app: f.app } : {}),
                ...(f.q ? { q: f.q } : {}),
            },
            { preserveScroll: true, preserveState: true },
        );
    };

    const act = (row: Row, action: 'cancel' | 'redeploy' | 'rollback') => {
        const question = {
            cancel: `Cancel this deployment of ${row.app.name}? A running deploy stops after its current step; the live release is not changed.`,
            redeploy: `Redeploy ${row.app.name} at ${row.commitSha?.slice(0, 7) ?? 'this commit'}?`,
            rollback: `Roll ${row.app.name} back to ${row.commitSha?.slice(0, 7) ?? 'this release'}?`,
        }[action];
        if (!window.confirm(question)) {
            return;
        }
        setError(null);
        router.post(
            `/apps/${row.app.ulid}/deployments/${row.ulid}/${action}`,
            { stay: true },
            {
                preserveScroll: true,
                onError: (errors) =>
                    setError(Object.values(errors)[0] ?? 'Request failed.'),
            },
        );
    };

    const submitSearch = (e: FormEvent) => {
        e.preventDefault();
        visit({ q: query.trim() });
    };

    return (
        <>
            <Head title="Deployments" />
            <div className="mx-auto flex w-full max-w-[1300px] flex-1 flex-col gap-6 p-6 lg:p-10">
                <header>
                    <h1 className="text-2xl font-bold tracking-tight">
                        Deployment Center
                    </h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        Every deployment of this project&apos;s apps. Stats
                        cover the last 30 days.
                    </p>
                </header>

                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
                    <Stat
                        label="Deployments"
                        value={String(stats.total)}
                        hint={`${stats.inProgress} in progress now`}
                    />
                    <Stat
                        label="Success rate"
                        value={
                            stats.successRate === null
                                ? '—'
                                : `${stats.successRate}%`
                        }
                        hint={`${stats.succeeded} succeeded · ${stats.failed} failed`}
                    />
                    <Stat label="Cancelled" value={String(stats.cancelled)} />
                    <Stat
                        label="Average duration"
                        value={duration(stats.avgDurationSeconds)}
                        hint="successful deploys"
                    />
                    <Stat
                        label="Slowest"
                        value={duration(stats.maxDurationSeconds)}
                    />
                </div>

                <section
                    aria-labelledby="daily-title"
                    className="rounded-xl border bg-card p-5 shadow-2xs"
                >
                    <h2 id="daily-title" className="text-sm font-semibold">
                        Last 14 days
                    </h2>
                    <div className="mt-3 h-40" aria-hidden="true">
                        <ResponsiveContainer width="100%" height="100%">
                            <BarChart
                                data={stats.daily}
                                margin={{
                                    top: 4,
                                    right: 4,
                                    bottom: 0,
                                    left: 0,
                                }}
                            >
                                <CartesianGrid
                                    stroke="var(--color-border)"
                                    vertical={false}
                                />
                                <XAxis
                                    dataKey="date"
                                    tickFormatter={(d: string) =>
                                        new Date(
                                            `${d}T00:00:00`,
                                        ).toLocaleDateString(undefined, {
                                            month: 'short',
                                            day: 'numeric',
                                        })
                                    }
                                    tick={{
                                        fontSize: 11,
                                        fill: 'var(--color-muted-foreground)',
                                    }}
                                    stroke="var(--color-border)"
                                    minTickGap={20}
                                />
                                <YAxis
                                    allowDecimals={false}
                                    width={28}
                                    tick={{
                                        fontSize: 11,
                                        fill: 'var(--color-muted-foreground)',
                                    }}
                                    stroke="var(--color-border)"
                                />
                                <Tooltip
                                    contentStyle={{
                                        background: 'var(--color-popover)',
                                        border: '1px solid var(--color-border)',
                                        borderRadius: 6,
                                        fontSize: 12,
                                    }}
                                />
                                <Bar
                                    dataKey="succeeded"
                                    name="Succeeded"
                                    stackId="a"
                                    fill="#10b981"
                                    isAnimationActive={false}
                                />
                                <Bar
                                    dataKey="failed"
                                    name="Failed"
                                    stackId="a"
                                    fill="#ef4444"
                                    isAnimationActive={false}
                                />
                                <Bar
                                    dataKey="other"
                                    name="Cancelled / in progress"
                                    stackId="a"
                                    fill="#94a3b8"
                                    isAnimationActive={false}
                                />
                            </BarChart>
                        </ResponsiveContainer>
                    </div>
                    <p className="sr-only">
                        {stats.daily
                            .map(
                                (d) =>
                                    `${d.date}: ${d.succeeded} succeeded, ${d.failed} failed, ${d.other} other`,
                            )
                            .join('; ')}
                    </p>
                </section>

                <div className="flex flex-wrap items-center gap-2">
                    <div
                        role="group"
                        aria-label="Outcome"
                        className="flex flex-wrap gap-1.5"
                    >
                        {OUTCOMES.map((o) => (
                            <button
                                key={o.key}
                                type="button"
                                aria-pressed={filters.outcome === o.key}
                                onClick={() => visit({ outcome: o.key })}
                                className={`rounded-full border px-3 py-1 text-xs font-medium ${filters.outcome === o.key ? 'border-primary bg-primary text-primary-foreground' : 'text-muted-foreground hover:border-primary/40 hover:text-foreground'}`}
                            >
                                {o.label}
                            </button>
                        ))}
                    </div>
                    <select
                        value={filters.app ?? ''}
                        onChange={(e) => visit({ app: e.target.value || null })}
                        aria-label="App"
                        className="h-8 rounded-md border border-input bg-background px-2 text-sm"
                    >
                        <option value="">All apps</option>
                        {apps.map((a) => (
                            <option key={a.ulid} value={a.ulid}>
                                {a.name}
                            </option>
                        ))}
                    </select>
                    <form onSubmit={submitSearch} className="relative">
                        <Search className="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-muted-foreground" />
                        <Input
                            type="search"
                            value={query}
                            onChange={(e) => setQuery(e.target.value)}
                            placeholder="Commit, branch or message"
                            aria-label="Search deployments"
                            className="h-8 w-64 pl-8 text-sm"
                        />
                    </form>
                </div>

                {error ? (
                    <p role="alert" className="text-sm text-destructive">
                        {error}
                    </p>
                ) : null}

                {deployments.data.length === 0 ? (
                    <div className="rounded-xl border border-dashed p-10 text-center text-sm text-muted-foreground">
                        No deployments match.
                    </div>
                ) : (
                    <div className="overflow-x-auto rounded-xl border bg-card shadow-2xs">
                        <table className="w-full text-sm">
                            <thead className="border-b bg-muted/30 text-left text-xs text-muted-foreground">
                                <tr>
                                    <th className="px-4 py-2.5 font-medium">
                                        App
                                    </th>
                                    <th className="px-4 py-2.5 font-medium">
                                        Status
                                    </th>
                                    <th className="px-4 py-2.5 font-medium">
                                        Commit
                                    </th>
                                    <th className="px-4 py-2.5 font-medium">
                                        Trigger
                                    </th>
                                    <th className="px-4 py-2.5 font-medium">
                                        Started
                                    </th>
                                    <th className="px-4 py-2.5 font-medium">
                                        Duration
                                    </th>
                                    <th className="px-4 py-2.5 text-right font-medium">
                                        Actions
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {deployments.data.map((d) => (
                                    <tr key={d.ulid} className="align-top">
                                        <td className="px-4 py-3">
                                            <Link
                                                href={`/apps/${d.app.ulid}`}
                                                className="font-medium text-primary hover:underline"
                                            >
                                                {d.app.name}
                                            </Link>
                                            <div className="text-xs text-muted-foreground">
                                                {d.app.server}
                                            </div>
                                        </td>
                                        <td className="px-4 py-3">
                                            <DeploymentStatusDot
                                                status={d.status}
                                            />
                                            {d.cancelRequested &&
                                            !FINISHED.includes(d.status) ? (
                                                <div className="mt-0.5 text-xs text-muted-foreground">
                                                    Cancelling…
                                                </div>
                                            ) : null}
                                        </td>
                                        <td className="max-w-[320px] px-4 py-3">
                                            <div className="font-mono text-xs">
                                                {d.branch}
                                                {d.commitSha
                                                    ? ` @ ${d.commitSha.slice(0, 7)}`
                                                    : ''}
                                            </div>
                                            {d.commitMessage ? (
                                                <div className="truncate text-xs text-muted-foreground">
                                                    {d.commitMessage}
                                                </div>
                                            ) : null}
                                            {d.failureReason ? (
                                                <div className="mt-0.5 text-xs text-destructive">
                                                    {d.failureReason}
                                                </div>
                                            ) : null}
                                        </td>
                                        <td className="px-4 py-3 text-xs">
                                            <div className="capitalize">
                                                {d.trigger}
                                            </div>
                                            <div className="text-muted-foreground">
                                                {d.triggeredBy ?? 'Automatic'}
                                            </div>
                                        </td>
                                        <td className="px-4 py-3 text-xs text-muted-foreground">
                                            {d.createdAt ? (
                                                <time
                                                    dateTime={d.createdAt}
                                                    title={new Date(
                                                        d.createdAt,
                                                    ).toLocaleString()}
                                                >
                                                    {timeAgo(d.createdAt)}
                                                </time>
                                            ) : (
                                                '—'
                                            )}
                                        </td>
                                        <td className="px-4 py-3 text-xs tabular-nums">
                                            {duration(d.durationSeconds)}
                                        </td>
                                        <td className="px-4 py-3">
                                            <div className="flex justify-end gap-1">
                                                <Button
                                                    variant="ghost"
                                                    size="sm"
                                                    onClick={() => setLogRow(d)}
                                                >
                                                    <FileText className="mr-1 size-3.5" />
                                                    Log
                                                </Button>
                                                {canDeploy && d.canCancel ? (
                                                    <Button
                                                        variant="ghost"
                                                        size="sm"
                                                        onClick={() =>
                                                            act(d, 'cancel')
                                                        }
                                                    >
                                                        <Square className="mr-1 size-3.5" />
                                                        Cancel
                                                    </Button>
                                                ) : null}
                                                {canDeploy &&
                                                FINISHED.includes(d.status) ? (
                                                    <Button
                                                        variant="ghost"
                                                        size="sm"
                                                        onClick={() =>
                                                            act(d, 'redeploy')
                                                        }
                                                        title="Deploy this commit again"
                                                    >
                                                        <RotateCcw className="mr-1 size-3.5" />
                                                        Redeploy
                                                    </Button>
                                                ) : null}
                                                {canDeploy &&
                                                d.status === 'completed' ? (
                                                    <Button
                                                        variant="ghost"
                                                        size="sm"
                                                        onClick={() =>
                                                            act(d, 'rollback')
                                                        }
                                                        title="Switch back to this release"
                                                    >
                                                        <Undo2 className="mr-1 size-3.5" />
                                                        Roll back
                                                    </Button>
                                                ) : null}
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                <Pager meta={deployments.meta} />
            </div>

            <LogDialog row={logRow} onClose={() => setLogRow(null)} />
        </>
    );
}

DeploymentsIndex.layout = {
    breadcrumbs: [{ title: 'Deployments', href: '/deployments' }],
};
