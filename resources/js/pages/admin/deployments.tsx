import { Head } from '@inertiajs/react';
import {
    AdminFilters,
    AdminTable,
    Cell,
    EmptyRow,
    FilterSelect,
    formatDateTime,
    Row,
} from '@/components/upentra/admin-table';
import { DeploymentStatusDot } from '@/components/upentra/deployment-status';
import { Pager } from '@/components/upentra/pager';
import type { Paged } from '@/components/upentra/pager';
import type { DeploymentState } from '@/types/apps';

type DeploymentRow = {
    ulid: string;
    application: string | null;
    server: string | null;
    team: string | null;
    status: DeploymentState;
    statusLabel: string;
    trigger: string;
    branch: string;
    commit: string | null;
    failureReason: string | null;
    duration: number | null;
    createdAt: string | null;
};

function formatDuration(seconds: number | null): string {
    if (seconds === null) {
        return '—';
    }

    const minutes = Math.floor(seconds / 60);

    return minutes > 0 ? `${minutes}m ${seconds % 60}s` : `${seconds}s`;
}

export default function AdminDeployments({
    deployments,
    filters,
    statuses,
}: {
    deployments: Paged<DeploymentRow>;
    filters: { q: string | null; status: string | null };
    statuses: { value: string; label: string }[];
}) {
    return (
        <>
            <Head title="Deployments" />
            <div className="flex flex-1 flex-col gap-5 p-6 lg:p-8">
                <div>
                    <h1 className="text-3xl font-semibold tracking-tight">
                        Deployments
                    </h1>
                    <p className="mt-1 text-muted-foreground">
                        Every team&apos;s deployments, newest first.
                    </p>
                </div>
                <AdminFilters filters={filters} placeholder="App or team">
                    {(set) => (
                        <FilterSelect
                            label="Status"
                            value={filters.status}
                            options={statuses}
                            allLabel="Any status"
                            onChange={(v) => set('status', v)}
                        />
                    )}
                </AdminFilters>
                <AdminTable
                    columns={[
                        'App',
                        'Team',
                        'Status',
                        'Commit',
                        'Took',
                        'Started',
                    ]}
                    minWidth={880}
                >
                    {deployments.data.length === 0 ? (
                        <EmptyRow columns={6}>
                            No deployments match these filters.
                        </EmptyRow>
                    ) : (
                        deployments.data.map((deployment) => (
                            <Row key={deployment.ulid}>
                                <Cell>
                                    <div className="font-medium">
                                        {deployment.application ?? '—'}
                                    </div>
                                    <div className="text-xs text-muted-foreground">
                                        on {deployment.server ?? '—'}
                                    </div>
                                </Cell>
                                <Cell>{deployment.team ?? '—'}</Cell>
                                <Cell>
                                    <DeploymentStatusDot
                                        status={deployment.status}
                                        live={false}
                                    />
                                    {deployment.failureReason ? (
                                        <div className="mt-1 max-w-sm text-xs text-destructive">
                                            {deployment.failureReason}
                                        </div>
                                    ) : null}
                                </Cell>
                                <Cell>
                                    <span className="font-mono text-xs">
                                        {deployment.commit ?? '—'}
                                    </span>
                                    <div className="text-xs text-muted-foreground">
                                        {deployment.branch},{' '}
                                        {deployment.trigger}
                                    </div>
                                </Cell>
                                <Cell className="tabular-nums">
                                    {formatDuration(deployment.duration)}
                                </Cell>
                                <Cell className="text-muted-foreground">
                                    {formatDateTime(deployment.createdAt)}
                                </Cell>
                            </Row>
                        ))
                    )}
                </AdminTable>
                <Pager meta={deployments.meta} />
            </div>
        </>
    );
}

AdminDeployments.layout = {
    breadcrumbs: [
        { title: 'Super admin', href: '/admin' },
        { title: 'Deployments', href: '/admin/deployments' },
    ],
};
