import { Head, router } from '@inertiajs/react';
import { useEffect } from 'react';
import {
    AdminTable,
    Cell,
    EmptyRow,
    formatDateTime,
    Row,
} from '@/components/upentra/admin-table';
import { StatusDot } from '@/components/upentra/status-dot';
import { BACKGROUND_HEADERS } from '@/lib/json-request';
import type { Status } from '@/components/upentra/status-dot';

type Report = {
    checks: {
        name: string;
        status: 'ok' | 'warning' | 'down';
        summary: string;
    }[];
    queues: { name: string; size: number | null }[];
    servers: {
        ready: number;
        offline: number;
        failed: number;
        suspended: number;
    };
    recentFailedJobs: {
        uuid: string;
        queue: string;
        job: string;
        error: string;
        failedAt: string;
    }[];
    platform: { users: number; teams: number; deploymentsToday: number };
};

const dot: Record<Report['checks'][number]['status'], Status> = {
    ok: 'ready',
    warning: 'pending',
    down: 'failed',
};

const dotLabel: Record<Report['checks'][number]['status'], string> = {
    ok: 'OK',
    warning: 'Warning',
    down: 'Down',
};

const POLL_MS = 30_000;

export default function AdminHealth({
    report,
    checkedAt,
}: {
    report: Report;
    checkedAt: string;
}) {
    // Refresh while the tab is visible; hidden tabs don't poll.
    useEffect(() => {
        const id = window.setInterval(() => {
            if (document.visibilityState === 'visible') {
                router.reload({
                    only: ['report', 'checkedAt'],
                    headers: BACKGROUND_HEADERS,
                });
            }
        }, POLL_MS);

        return () => window.clearInterval(id);
    }, []);

    const problems = report.checks.filter((c) => c.status !== 'ok').length;
    const counts = [
        { label: 'Users', value: report.platform.users },
        { label: 'Teams', value: report.platform.teams },
        { label: 'Deployments today', value: report.platform.deploymentsToday },
    ];
    const servers = [
        { label: 'Ready', value: report.servers.ready },
        { label: 'Offline', value: report.servers.offline },
        { label: 'Failed', value: report.servers.failed },
        { label: 'Suspended', value: report.servers.suspended },
    ];

    return (
        <>
            <Head title="Overview" />
            <div className="flex flex-1 flex-col gap-6 p-6 lg:p-8">
                <div>
                    <h1 className="text-3xl font-semibold tracking-tight">
                        {problems === 0
                            ? 'Everything is running'
                            : `${problems} ${problems === 1 ? 'check needs' : 'checks need'} attention`}
                    </h1>
                    <p className="mt-1 text-muted-foreground">
                        Checked {formatDateTime(checkedAt)}. Refreshes every 30
                        seconds.
                    </p>
                </div>

                <AdminTable
                    columns={['Service', 'Status', 'Details']}
                    minWidth={520}
                >
                    {report.checks.map((check) => (
                        <Row key={check.name}>
                            <Cell className="font-medium">{check.name}</Cell>
                            <Cell>
                                <StatusDot
                                    status={dot[check.status]}
                                    label={dotLabel[check.status]}
                                />
                            </Cell>
                            <Cell className="text-muted-foreground">
                                {check.summary}
                            </Cell>
                        </Row>
                    ))}
                </AdminTable>

                <div className="grid gap-8 lg:grid-cols-3">
                    <section>
                        <h2 className="mb-2 text-lg font-semibold">Platform</h2>
                        <dl className="flex flex-col gap-2">
                            {counts.map((item) => (
                                <div
                                    key={item.label}
                                    className="flex justify-between border-b pb-2"
                                >
                                    <dt className="text-muted-foreground">
                                        {item.label}
                                    </dt>
                                    <dd className="font-semibold tabular-nums">
                                        {item.value.toLocaleString()}
                                    </dd>
                                </div>
                            ))}
                        </dl>
                    </section>
                    <section>
                        <h2 className="mb-2 text-lg font-semibold">Servers</h2>
                        <dl className="flex flex-col gap-2">
                            {servers.map((item) => (
                                <div
                                    key={item.label}
                                    className="flex justify-between border-b pb-2"
                                >
                                    <dt className="text-muted-foreground">
                                        {item.label}
                                    </dt>
                                    <dd className="font-semibold tabular-nums">
                                        {item.value.toLocaleString()}
                                    </dd>
                                </div>
                            ))}
                        </dl>
                    </section>
                    <section>
                        <h2 className="mb-2 text-lg font-semibold">
                            Jobs waiting
                        </h2>
                        <dl className="flex flex-col gap-2">
                            {report.queues.map((queue) => (
                                <div
                                    key={queue.name}
                                    className="flex justify-between border-b pb-2"
                                >
                                    <dt className="font-mono text-xs text-muted-foreground">
                                        {queue.name}
                                    </dt>
                                    <dd className="font-semibold tabular-nums">
                                        {queue.size === null
                                            ? 'Unknown'
                                            : queue.size.toLocaleString()}
                                    </dd>
                                </div>
                            ))}
                        </dl>
                    </section>
                </div>

                <section className="flex flex-col gap-2">
                    <div className="flex flex-wrap items-baseline justify-between gap-2">
                        <h2 className="text-lg font-semibold">
                            Recent failed jobs
                        </h2>
                        <a
                            href="/horizon/failed"
                            className="text-sm font-medium hover:underline"
                        >
                            Open Horizon
                        </a>
                    </div>
                    <AdminTable columns={['Job', 'Queue', 'Error', 'Failed']}>
                        {report.recentFailedJobs.length === 0 ? (
                            <EmptyRow columns={4}>No failed jobs.</EmptyRow>
                        ) : (
                            report.recentFailedJobs.map((job) => (
                                <Row key={job.uuid}>
                                    <Cell className="font-medium">
                                        {job.job}
                                    </Cell>
                                    <Cell className="font-mono text-xs">
                                        {job.queue}
                                    </Cell>
                                    <Cell className="max-w-md text-xs break-words text-muted-foreground">
                                        {job.error}
                                    </Cell>
                                    <Cell className="whitespace-nowrap text-muted-foreground">
                                        {formatDateTime(job.failedAt)}
                                    </Cell>
                                </Row>
                            ))
                        )}
                    </AdminTable>
                </section>
            </div>
        </>
    );
}

AdminHealth.layout = {
    breadcrumbs: [
        { title: 'Super admin', href: '/admin' },
        { title: 'Overview', href: '/admin/health' },
    ],
};
