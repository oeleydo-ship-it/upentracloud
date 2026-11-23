import { Head, Link, router, usePage } from '@inertiajs/react';
import { useEcho } from '@laravel/echo-react';
import { Check, Copy } from 'lucide-react';
import { useEffect, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { CronPanel } from '@/components/upentra/cron-panel';
import { DatabasesPanel } from '@/components/upentra/databases-panel';
import { ProvisioningSteps } from '@/components/upentra/provisioning-steps';
import { ServerMetrics } from '@/components/upentra/server-metrics';
import { ServerStatusDot } from '@/components/upentra/server-status';
import { ServerTabs, tabFromUrl } from '@/components/upentra/server-tabs';
import type { ServerTab } from '@/components/upentra/server-tabs';
import { ServiceStatus } from '@/components/upentra/service-status';
import { TaskLog } from '@/components/upentra/task-log';
import { WorkersPanel } from '@/components/upentra/workers-panel';
import { useClipboard } from '@/hooks/use-clipboard';
import type {
    CronJobRow,
    DatabaseRow,
    DatabaseUserRow,
    OneTimePassword,
    WorkerRow,
} from '@/types/operate';
import type {
    ServerDetail,
    ServerMetric,
    ServerStep,
    ServerTask,
} from '@/types/servers';

const SETTING_UP = [
    'pending',
    'creating',
    'waiting_for_ip',
    'connecting',
    'provisioning',
    'deleting',
];

function percent(used: number, total: number): string {
    return total > 0 ? `${Math.round((used / total) * 100)}%` : '—';
}

export default function ShowServer({
    server,
    steps,
    tasks,
    latestMetric,
    apps,
    databases,
    databaseUsers,
    cronJobs,
    workers,
    laravelApps,
    cronPresets,
    can,
}: {
    server: ServerDetail;
    steps: ServerStep[];
    tasks: ServerTask[];
    latestMetric: ServerMetric | null;
    apps: { ulid: string; name: string; typeLabel: string }[];
    databases: DatabaseRow[];
    databaseUsers: DatabaseUserRow[];
    cronJobs: CronJobRow[];
    workers: WorkerRow[];
    laravelApps: { ulid: string; name: string }[];
    cronPresets: Record<string, string>;
    can: { manage: boolean; manageDatabases: boolean };
}) {
    const page = usePage();
    const errors = page.props.errors as Record<string, string | undefined>;
    // Flash data only lives for one response; keep the command after background reloads.
    const flashedCommand = (page.flash as { byoCommand?: string } | undefined)
        ?.byoCommand;
    const [byoCommand, setByoCommand] = useState(flashedCommand);
    useEffect(() => {
        if (flashedCommand) {
            setByoCommand(flashedCommand);
        }
    }, [flashedCommand]);
    const [copied, copy] = useClipboard();
    // The one-time database password is flashed once; keep it while the page stays open.
    const flashedPassword = (
        page.flash as { databasePassword?: OneTimePassword } | undefined
    )?.databasePassword;
    const [dbPassword, setDbPassword] = useState<OneTimePassword | null>(
        flashedPassword ?? null,
    );
    useEffect(() => {
        if (flashedPassword) {
            setDbPassword(flashedPassword);
        }
    }, [flashedPassword]);
    const [tab, setTab] = useState<ServerTab>(() => tabFromUrl());
    const changeTab = (next: ServerTab) => {
        setTab(next);
        const url = new URL(window.location.href);
        url.searchParams.set('tab', next);
        window.history.replaceState(window.history.state, '', url);
    };
    const [selectedTask, setSelectedTask] = useState<string | null>(null);
    // Live chunks received since `tasks` was last loaded from the server.
    const [live, setLive] = useState<Record<string, string>>({});
    useEffect(() => setLive({}), [tasks]);
    const settingUp = SETTING_UP.includes(server.status);
    const operating = ['ready', 'offline', 'suspended'].includes(server.status);
    const reloadProps = { only: ['server', 'steps', 'tasks', 'latestMetric'] };

    useEcho<{ taskUlid: string; chunk: string }>(
        `servers.${server.ulid}`,
        '.ServerTaskOutput',
        (event) =>
            setLive((prev) => ({
                ...prev,
                [event.taskUlid]: (prev[event.taskUlid] ?? '') + event.chunk,
            })),
        [server.ulid],
    );
    useEcho<{ status: string }>(
        `servers.${server.ulid}`,
        '.ServerStatusChanged',
        (event) =>
            // A deleted server has no page left to reload.
            event.status === 'deleted'
                ? router.visit('/servers', { replace: true })
                : router.reload(reloadProps),
        [server.ulid],
    );

    // Fallback while setting up, in case the websocket isn't connected.
    // Starts and stops as the status changes (also after a retry from Failed).
    useEffect(() => {
        if (!settingUp) {
            return;
        }

        const timer = window.setInterval(
            () => router.reload({ only: ['server', 'steps', 'tasks'] }),
            5000,
        );

        return () => window.clearInterval(timer);
    }, [settingUp]);

    // If the server disappears (deleted elsewhere), a background refresh gets a 404:
    // go to the server list instead of showing an error page. Leaving the page also
    // cancels any refresh still in flight.
    useEffect(() => {
        const stop = router.on('httpException', (event) => {
            if (event.detail.response.status === 404) {
                event.preventDefault();
                router.visit('/servers', { replace: true });
            }
        });

        return () => {
            stop();
            router.cancelAll({ async: true, prefetch: false, sync: false });
        };
    }, []);

    const latestTask = tasks[0];
    const latestOutput = latestTask
        ? latestTask.output + (live[latestTask.ulid] ?? '')
        : '';
    const post = (action: string) =>
        router.post(
            `/servers/${server.ulid}/${action}`,
            {},
            { preserveScroll: true },
        );

    return (
        <>
            <Head title={server.name} />
            <div className="flex flex-1 flex-col gap-8 p-6 lg:p-8">
                <header className="flex flex-wrap items-start justify-between gap-4">
                    <div className="flex flex-col gap-1">
                        <h1 className="text-3xl font-semibold tracking-tight">
                            {server.name}
                        </h1>
                        <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-muted-foreground">
                            <ServerStatusDot
                                status={server.status}
                                label={server.statusLabel}
                            />
                            <span>
                                {server.provider
                                    ? `${server.provider} · ${server.region} · ${server.size}`
                                    : 'Your own server'}
                            </span>
                            {server.ipv4 ? (
                                <span className="font-mono text-xs text-foreground">
                                    {server.ipv4}
                                </span>
                            ) : null}
                        </div>
                    </div>
                    {can.manage ? (
                        <div className="flex flex-wrap gap-2">
                            {['ready', 'offline'].includes(server.status) ? (
                                <Button
                                    variant="outline"
                                    onClick={() => post('reboot')}
                                >
                                    Reboot
                                </Button>
                            ) : null}
                            {server.mode !== 'byo' &&
                            server.status === 'ready' ? (
                                <Button
                                    variant="outline"
                                    onClick={() => post('power-off')}
                                >
                                    Power off
                                </Button>
                            ) : null}
                            {server.mode !== 'byo' &&
                            server.status === 'offline' ? (
                                <Button
                                    variant="outline"
                                    onClick={() => post('power-on')}
                                >
                                    Power on
                                </Button>
                            ) : null}
                            {server.status !== 'deleting' ? (
                                <Button
                                    variant="ghost"
                                    className="text-destructive"
                                    onClick={() => {
                                        const question =
                                            server.mode === 'byo'
                                                ? `Disconnect ${server.name}? Upentra stops managing it. Nothing on the server is removed.`
                                                : `Delete ${server.name}? The server and everything on it will be destroyed at ${server.provider}.`;
                                        if (confirm(question)) {
                                            // In-flight background refreshes would 404 once it's gone.
                                            router.cancelAll({
                                                async: true,
                                                prefetch: false,
                                                sync: false,
                                            });
                                            router.delete(
                                                `/servers/${server.ulid}`,
                                            );
                                        }
                                    }}
                                >
                                    {server.mode === 'byo'
                                        ? 'Disconnect'
                                        : 'Delete server'}
                                </Button>
                            ) : null}
                        </div>
                    ) : null}
                </header>
                {errors.server ? <InputError message={errors.server} /> : null}

                {server.status === 'failed' && server.failureReason ? (
                    <div
                        role="alert"
                        className="max-w-4xl rounded-lg border border-halt/40 bg-halt/5 p-4"
                    >
                        <p className="font-medium text-halt">Setup stopped</p>
                        <p className="mt-1">{server.failureReason}</p>
                    </div>
                ) : null}

                {server.mode === 'byo' && server.status === 'pending' ? (
                    <section
                        aria-labelledby="connect"
                        className="flex max-w-4xl flex-col gap-3 rounded-lg border bg-card p-5"
                    >
                        <h2 id="connect" className="text-base font-semibold">
                            Connect your server
                        </h2>
                        <p className="text-muted-foreground">
                            Run this once on {server.ipv4} as root. It adds the
                            Upentra key and tells us the server is ready. The
                            command works for 60 minutes.
                        </p>
                        {byoCommand ? (
                            <div className="flex items-center gap-2">
                                <code className="min-w-0 flex-1 truncate rounded-md border bg-mist px-3 py-2 text-xs dark:bg-background">
                                    {byoCommand}
                                </code>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() => copy(byoCommand)}
                                >
                                    {copied === byoCommand ? (
                                        <Check className="size-4" />
                                    ) : (
                                        <Copy className="size-4" />
                                    )}
                                    {copied === byoCommand ? 'Copied' : 'Copy'}
                                </Button>
                            </div>
                        ) : can.manage ? (
                            <div>
                                <Button
                                    variant="outline"
                                    onClick={() => post('byo-command')}
                                >
                                    Show a new install command
                                </Button>
                            </div>
                        ) : null}
                        {can.manage ? (
                            <details className="text-muted-foreground">
                                <summary className="cursor-pointer">
                                    Add the key by hand instead
                                </summary>
                                <div className="mt-3 flex flex-col gap-3">
                                    <p>
                                        Append this line to
                                        /root/.ssh/authorized_keys on the
                                        server, then check the connection.
                                    </p>
                                    <code className="block rounded-md border bg-mist px-3 py-2 text-xs break-all dark:bg-background">
                                        {server.publicKey}
                                    </code>
                                    <div>
                                        <Button
                                            variant="outline"
                                            onClick={() => post('connect')}
                                        >
                                            Check connection
                                        </Button>
                                    </div>
                                </div>
                            </details>
                        ) : null}
                        <p className="text-xs text-muted-foreground">
                            Waiting for your server to call in…
                        </p>
                    </section>
                ) : null}

                {server.status === 'offline' && server.unreachableSince ? (
                    <div
                        role="alert"
                        className="max-w-4xl rounded-lg border border-halt/40 bg-halt/5 p-4"
                    >
                        <p className="font-medium text-halt">No heartbeat</p>
                        <p className="mt-1">
                            This server stopped reporting at{' '}
                            {new Date(server.unreachableSince).toLocaleString()}
                            . It comes back online on its own as soon as it
                            reports again.
                        </p>
                    </div>
                ) : null}

                {operating ? (
                    <ServerTabs value={tab} onChange={changeTab} />
                ) : null}

                {operating && tab === 'overview' && server.hasAgent ? (
                    <div className="flex max-w-6xl flex-col gap-8">
                        <ServiceStatus
                            services={server.serviceStatus}
                            canUpdateAgent={
                                can.manage && server.status === 'ready'
                            }
                            onUpdateAgent={() => post('agent')}
                        />
                        <ServerMetrics serverUlid={server.ulid} />
                    </div>
                ) : null}

                {operating && tab === 'databases' ? (
                    <div
                        id="server-panel"
                        role="tabpanel"
                        aria-labelledby="tab-databases"
                    >
                        <DatabasesPanel
                            serverUlid={server.ulid}
                            databases={databases}
                            users={databaseUsers}
                            postgresInstalled={server.postgresInstalled}
                            canManage={
                                can.manageDatabases && server.status === 'ready'
                            }
                            password={dbPassword}
                        />
                    </div>
                ) : null}

                {operating && tab === 'cron' ? (
                    <div
                        id="server-panel"
                        role="tabpanel"
                        aria-labelledby="tab-cron"
                    >
                        <CronPanel
                            serverUlid={server.ulid}
                            jobs={cronJobs}
                            presets={cronPresets}
                            laravelApps={laravelApps}
                            outOfSync={server.crontabOutOfSync}
                            canManage={can.manage}
                        />
                    </div>
                ) : null}

                {operating && tab === 'workers' ? (
                    <div
                        id="server-panel"
                        role="tabpanel"
                        aria-labelledby="tab-workers"
                    >
                        <WorkersPanel
                            serverUlid={server.ulid}
                            workers={workers}
                            laravelApps={laravelApps}
                            outOfSync={server.workersOutOfSync}
                            canManage={can.manage}
                        />
                    </div>
                ) : null}

                {operating && tab === 'activity' ? (
                    <div
                        id="server-panel"
                        role="tabpanel"
                        aria-labelledby="tab-activity"
                        className="grid max-w-6xl gap-6 lg:grid-cols-[18rem_1fr]"
                    >
                        <ul className="flex flex-col divide-y self-start rounded-lg border bg-card">
                            {tasks.length === 0 ? (
                                <li className="px-3 py-2 text-muted-foreground">
                                    Nothing has run on this server yet.
                                </li>
                            ) : null}
                            {tasks.map((task) => (
                                <li key={task.ulid}>
                                    <button
                                        type="button"
                                        aria-pressed={
                                            (selectedTask ?? tasks[0]?.ulid) ===
                                            task.ulid
                                        }
                                        onClick={() =>
                                            setSelectedTask(task.ulid)
                                        }
                                        className="flex w-full flex-col items-start px-3 py-2 text-left hover:bg-accent aria-pressed:bg-accent"
                                    >
                                        <span className="text-sm font-medium">
                                            {task.name}
                                        </span>
                                        <span className="text-xs text-muted-foreground">
                                            {task.status === 'finished'
                                                ? 'Done'
                                                : task.status === 'running'
                                                  ? 'Running'
                                                  : task.status === 'pending'
                                                    ? 'Waiting'
                                                    : 'Failed'}
                                            {task.startedAt
                                                ? ` · ${new Date(task.startedAt).toLocaleString()}`
                                                : ''}
                                        </span>
                                    </button>
                                </li>
                            ))}
                        </ul>
                        {(() => {
                            const shown = tasks.find(
                                (t) =>
                                    t.ulid === (selectedTask ?? tasks[0]?.ulid),
                            );

                            return shown ? (
                                <TaskLog
                                    title={shown.name}
                                    output={
                                        shown.output + (live[shown.ulid] ?? '')
                                    }
                                    live={shown.status === 'running'}
                                />
                            ) : null;
                        })()}
                    </div>
                ) : null}

                <div
                    hidden={operating && tab !== 'overview'}
                    {...(operating && tab === 'overview'
                        ? {
                              id: 'server-panel',
                              role: 'tabpanel',
                              'aria-labelledby': 'tab-overview',
                          }
                        : {})}
                    className="grid max-w-6xl gap-8 lg:grid-cols-[18rem_1fr]"
                >
                    <section
                        aria-labelledby="setup"
                        className="flex flex-col gap-4"
                    >
                        <h2 id="setup" className="text-base font-semibold">
                            Setup
                        </h2>
                        <ProvisioningSteps
                            steps={steps}
                            canRetry={can.manage}
                            onRetry={() => post('retry')}
                        />
                        {latestMetric ? (
                            <dl className="mt-4 grid grid-cols-3 gap-3 rounded-lg border bg-card p-4">
                                <div>
                                    <dt className="text-xs text-muted-foreground">
                                        CPU
                                    </dt>
                                    <dd className="text-xl font-semibold">
                                        {Math.round(latestMetric.cpuPercent)}%
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-xs text-muted-foreground">
                                        Memory
                                    </dt>
                                    <dd className="text-xl font-semibold">
                                        {percent(
                                            latestMetric.memoryUsedMb,
                                            latestMetric.memoryTotalMb,
                                        )}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-xs text-muted-foreground">
                                        Disk
                                    </dt>
                                    <dd className="text-xl font-semibold">
                                        {percent(
                                            latestMetric.diskUsedGb,
                                            latestMetric.diskTotalGb,
                                        )}
                                    </dd>
                                </div>
                            </dl>
                        ) : null}
                        {server.status === 'ready' || apps.length > 0 ? (
                            <div className="mt-4 flex flex-col gap-2">
                                <h2 className="text-base font-semibold">
                                    Apps
                                </h2>
                                {apps.length === 0 ? (
                                    <p className="text-muted-foreground">
                                        Nothing deployed here yet.{' '}
                                        <Link
                                            href="/apps/create"
                                            className="underline"
                                        >
                                            New app
                                        </Link>
                                    </p>
                                ) : (
                                    <ul className="divide-y rounded-lg border bg-card">
                                        {apps.map((a) => (
                                            <li
                                                key={a.ulid}
                                                className="flex items-center justify-between gap-2 px-3 py-2"
                                            >
                                                <Link
                                                    href={`/apps/${a.ulid}`}
                                                    className="font-medium hover:underline"
                                                >
                                                    {a.name}
                                                </Link>
                                                <span className="text-xs text-muted-foreground">
                                                    {a.typeLabel}
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </div>
                        ) : null}
                    </section>
                    <section
                        aria-labelledby="activity"
                        className="flex min-w-0 flex-col gap-4"
                    >
                        <h2 id="activity" className="text-base font-semibold">
                            {latestTask ? latestTask.name : 'Activity'}
                        </h2>
                        {latestTask ? (
                            <TaskLog
                                title={latestTask.name}
                                output={latestOutput}
                                live={latestTask.status === 'running'}
                            />
                        ) : (
                            <p className="text-muted-foreground">
                                Output from the server appears here once setup
                                starts.
                            </p>
                        )}
                    </section>
                </div>
            </div>
        </>
    );
}
