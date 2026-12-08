import { Head, Link } from '@inertiajs/react';
import {
    AdminTable,
    Cell,
    EmptyRow,
    formatDateTime,
    Row,
} from '@/components/upentra/admin-table';

type MachineRow = {
    ulid: string;
    team: string | null;
    app: string | null;
    appUlid: string | null;
    size: string;
    provider: string;
    region: string;
    status: string;
    outcome: string | null;
    minutes: number;
    reaped: boolean;
    createdAt: string;
};

const COLUMNS = [
    'App',
    'Team',
    'Machine',
    'Status',
    'Outcome',
    'Minutes',
    'Started',
];

function MachineRows({
    machines,
    empty,
}: {
    machines: MachineRow[];
    empty: string;
}) {
    if (machines.length === 0) {
        return <EmptyRow columns={COLUMNS.length}>{empty}</EmptyRow>;
    }

    return (
        <>
            {machines.map((machine) => (
                <Row key={machine.ulid}>
                    <Cell>
                        {machine.appUlid ? (
                            <Link
                                href={`/apps/${machine.appUlid}`}
                                className="font-medium hover:underline"
                            >
                                {machine.app}
                            </Link>
                        ) : (
                            <span className="text-muted-foreground">—</span>
                        )}
                    </Cell>
                    <Cell>{machine.team ?? '—'}</Cell>
                    <Cell>
                        <div className="font-medium">{machine.size}</div>
                        <div className="text-xs text-muted-foreground">
                            {machine.provider}, {machine.region}
                        </div>
                    </Cell>
                    <Cell className="capitalize">{machine.status}</Cell>
                    <Cell>
                        {machine.outcome
                            ? machine.outcome.replace('_', ' ')
                            : '—'}
                        {machine.reaped ? (
                            <div className="text-xs text-destructive">
                                Reaped
                            </div>
                        ) : null}
                    </Cell>
                    <Cell className="tabular-nums">{machine.minutes}</Cell>
                    <Cell className="text-muted-foreground">
                        {formatDateTime(machine.createdAt)}
                    </Cell>
                </Row>
            ))}
        </>
    );
}

export default function AdminBuildMachines({
    live,
    recent,
    reapedLastDay,
}: {
    live: MachineRow[];
    recent: MachineRow[];
    reapedLastDay: number;
}) {
    return (
        <>
            <Head title="Build machines" />
            <div className="flex flex-1 flex-col gap-6 p-6 lg:p-8">
                <div>
                    <h1 className="text-3xl font-semibold tracking-tight">
                        Build machines
                    </h1>
                    <p className="mt-1 text-muted-foreground">
                        Temporary Build boost machines running now and those
                        from the last 24 hours.{' '}
                        {reapedLastDay > 0
                            ? `${reapedLastDay} reaped in the last 24 hours: the deploy that started them didn't delete them.`
                            : 'None reaped in the last 24 hours.'}
                    </p>
                </div>
                <section className="flex flex-col gap-3">
                    <h2 className="text-base font-semibold">Running now</h2>
                    <AdminTable columns={COLUMNS} minWidth={880}>
                        <MachineRows
                            machines={live}
                            empty="No build machines are running."
                        />
                    </AdminTable>
                </section>
                <section className="flex flex-col gap-3">
                    <h2 className="text-base font-semibold">Last 24 hours</h2>
                    <AdminTable columns={COLUMNS} minWidth={880}>
                        <MachineRows
                            machines={recent}
                            empty="No build machines in the last 24 hours."
                        />
                    </AdminTable>
                </section>
            </div>
        </>
    );
}

AdminBuildMachines.layout = {
    breadcrumbs: [
        { title: 'Super admin', href: '/admin' },
        { title: 'Build machines', href: '/admin/build-machines' },
    ],
};
