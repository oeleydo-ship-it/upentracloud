import { Head, Link, router, usePage } from '@inertiajs/react';
import { postJson } from '@/lib/json-request';
import { useLiveEcho } from '@/lib/realtime';
import {
    Activity as ActivityIcon,
    ArrowLeft,
    Check,
    ChevronDown,
    ChevronRight,
    Copy,
    FolderGit2,
    Globe,
    HardDrive,
    Info,
    Plus,
    Power,
    RefreshCw,
    RotateCcw,
    Server as ServerIcon,
    Shield,
    Star,
    Terminal,
    Trash2,
    Wrench,
} from 'lucide-react';
import { type FormEvent, useEffect, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { CronPanel } from '@/components/upentra/cron-panel';
import type { CronApp } from '@/components/upentra/cron-panel';
import { DatabasesPanel } from '@/components/upentra/databases-panel';
import { DestroyServerDialog } from '@/components/upentra/destroy-server-dialog';
import { ProvisioningSteps } from '@/components/upentra/provisioning-steps';
import { ServerHealth } from '@/components/upentra/server-health';
import { ServerMetrics } from '@/components/upentra/server-metrics';
import { ServerStatusDot } from '@/components/upentra/server-status';
import { ServerTabs, tabFromUrl } from '@/components/upentra/server-tabs';
import type { ServerTab } from '@/components/upentra/server-tabs';
import { ServiceStatus } from '@/components/upentra/service-status';
import { SshPortSetting } from '@/components/upentra/ssh-port-setting';
import { ConnectionCheck } from '@/components/upentra/connection-check';
import { StatusDot } from '@/components/upentra/status-dot';
import { TaskLog } from '@/components/upentra/task-log';
import { WorkersPanel } from '@/components/upentra/workers-panel';
import { useClipboard } from '@/hooks/use-clipboard';
import type { QuotaStatus } from '@/components/upentra/plan-limit-alert';
import { useFavorites } from '@/hooks/use-favorites';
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

export type ServerSnapshotRow = {
    ulid: string;
    name: string;
    status: string;
    createdAt: string;
};

export type ServerBackupScheduleRow = {
    ulid: string;
    frequency: string;
    retentionDays: number;
    destinationName: string;
    lastRunAt: string | null;
};

const SETTING_UP = [
    'pending',
    'creating',
    'waiting_for_ip',
    'connecting',
    'provisioning',
    'deleting',
];

const STACK_SUBSTEPS: { key: string; label: string }[] = [
    { key: 'system', label: 'System & Swap' },
    { key: 'packages', label: 'Nginx & Supervisor' },
    { key: 'php', label: 'PHP 8.4' },
    { key: 'mysql', label: 'MySQL 8' },
    { key: 'redis', label: 'Redis' },
    { key: 'docker', label: 'Docker' },
    { key: 'node', label: 'Node 22 & Bun' },
    { key: 'firewall', label: 'UFW Firewall' },
    { key: 'user', label: 'Deploy User' },
    { key: 'toolchains', label: 'Go & Rust' },
    { key: 'ssh', label: 'SSH Hardening' },
];

const LOG_FILES: { value: string; label: string }[] = [
    { value: 'nginx_error', label: 'Nginx error.log' },
    { value: 'nginx_access', label: 'Nginx access.log' },
    { value: 'php_fpm', label: 'PHP 8.4-FPM' },
    { value: 'mysql', label: 'MySQL error.log' },
    { value: 'syslog', label: 'System log (syslog)' },
];

const CONSOLE_PRESETS = [
    { label: 'Uptime & Load', cmd: 'uptime' },
    { label: 'Memory (free -h)', cmd: 'free -h' },
    { label: 'Disk (df -h)', cmd: 'df -h /' },
    { label: 'Docker Containers', cmd: 'docker ps' },
    { label: 'Listening Ports', cmd: 'ss -tulpn' },
];

function percent(used: number, total: number): string {
    return total > 0 ? `${Math.round((used / total) * 100)}%` : '—';
}

function relativeTime(iso: string | null): string {
    if (!iso) {
        return '';
    }
    const diffSec = Math.max(
        0,
        Math.floor((Date.now() - new Date(iso).getTime()) / 1000),
    );
    if (diffSec < 60) {
        return 'just now';
    }
    const min = Math.floor(diffSec / 60);
    if (min < 60) {
        return `${min} minute${min === 1 ? '' : 's'} ago`;
    }
    const hr = Math.floor(min / 60);
    if (hr < 24) {
        return `${hr} hour${hr === 1 ? '' : 's'} ago`;
    }
    const days = Math.floor(hr / 24);
    return `${days} day${days === 1 ? '' : 's'} ago`;
}

function parseReachedSubsteps(output: string): string[] {
    const matches = output.matchAll(/^::step::\s*([a-z0-9_-]+)/gm);
    const seen: string[] = [];
    for (const m of matches) {
        if (!seen.includes(m[1])) {
            seen.push(m[1]);
        }
    }
    return seen;
}

function CopyField({
    label,
    value,
    copied,
    onCopy,
}: {
    label: string;
    value: string;
    copied: string | null;
    onCopy: (text: string) => void;
}) {
    return (
        <div className="space-y-1.5">
            <div className="text-xs font-medium text-foreground">{label}</div>
            <div className="flex items-center justify-between gap-2 rounded-md border bg-muted/40 px-3 py-2">
                <code className="min-w-0 truncate font-mono text-xs text-foreground">
                    {value}
                </code>
                <button
                    type="button"
                    onClick={() => onCopy(value)}
                    className="shrink-0 rounded p-1 text-primary transition-colors hover:bg-primary/10"
                    aria-label={`Copy ${label}`}
                    title={`Copy ${label}`}
                >
                    {copied === value ? (
                        <Check className="size-3.5 text-live" />
                    ) : (
                        <Copy className="size-3.5" />
                    )}
                </button>
            </div>
        </div>
    );
}

function AutomatedBackupsArtwork() {
    return (
        <svg
            aria-hidden="true"
            viewBox="0 0 280 180"
            fill="none"
            className="pointer-events-none hidden h-44 w-64 shrink-0 select-none sm:block"
        >
            <path
                d="M95 -10C120 28 84 62 118 96C152 130 212 108 250 148L290 190V-10H95Z"
                fill="#bae6fd"
                fillOpacity="0.55"
            />
            <path
                d="M145 -10C165 24 140 58 172 86C204 114 245 96 290 132V-10H145Z"
                fill="#7dd3fc"
                fillOpacity="0.45"
            />
            <polygon
                points="126,86 226,64 226,118 126,130"
                fill="#60a5fa"
                fillOpacity="0.28"
            />
            <circle
                cx="226"
                cy="91"
                r="14"
                fill="white"
                stroke="#38bdf8"
                strokeWidth="2"
            />
            <path
                d="M226 82C226 82 219 90 219 94.5C219 98.4 222.1 101.5 226 101.5C229.9 101.5 233 98.4 233 94.5C233 90 226 82 226 82Z"
                fill="#0284c7"
            />
            <path
                d="M118 58C118 58 84 96 84 118C84 136.8 99.2 152 118 152C136.8 152 152 136.8 152 118C152 96 118 58 118 58Z"
                fill="#2563eb"
            />
            <path
                d="M118 94C118 94 104 111 104 120.5C104 128.2 110.3 134.5 118 134.5C125.7 134.5 132 128.2 132 120.5C132 111 118 94 118 94Z"
                fill="white"
            />
        </svg>
    );
}

function SnapshotsArtwork() {
    return (
        <svg
            aria-hidden="true"
            viewBox="0 0 280 180"
            fill="none"
            className="pointer-events-none hidden h-44 w-64 shrink-0 select-none sm:block"
        >
            <path
                d="M110 -10C132 30 98 66 130 102C162 138 216 122 256 162L290 190V-10H110Z"
                fill="#fbcfe8"
                fillOpacity="0.65"
            />
            <path
                d="M160 -10C178 24 152 56 184 86C216 116 250 104 290 140V-10H160Z"
                fill="#f9a8d4"
                fillOpacity="0.45"
            />
            <path
                d="M114 60C114 60 82 96 82 117C82 134.7 96.3 149 114 149C131.7 149 146 134.7 146 117C146 96 114 60 114 60Z"
                fill="#93c5fd"
            />
            <path
                d="M114 94C114 94 101 110 101 119C101 126.2 106.8 132 114 132C121.2 132 127 126.2 127 119C127 110 114 94 114 94Z"
                fill="white"
                fillOpacity="0.85"
            />
            <path
                d="M150 60C150 60 118 96 118 117C118 134.7 132.3 149 150 149C167.7 149 182 134.7 182 117C182 96 150 60 150 60Z"
                fill="#2563eb"
            />
            <path
                d="M150 94C150 94 137 110 137 119C137 126.2 142.8 132 150 132C157.2 132 163 126.2 163 119C163 110 150 94 150 94Z"
                fill="white"
            />
        </svg>
    );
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
    cronApps = [],
    cronPresets,
    snapshots = [],
    backupSchedules = [],
    databaseQuota = null,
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
    cronApps?: CronApp[];
    cronPresets: Record<string, string>;
    snapshots?: ServerSnapshotRow[];
    backupSchedules?: ServerBackupScheduleRow[];
    databaseQuota?: QuotaStatus | null;
    can: { manage: boolean; operate?: boolean; manageDatabases: boolean };
}) {
    const page = usePage();
    const { currentTeam } = page.props;
    const errors = page.props.errors as Record<string, string | undefined>;
    const flashedCommand = (page.flash as { byoCommand?: string } | undefined)
        ?.byoCommand;
    const [byoCommand, setByoCommand] = useState(flashedCommand);
    // Back from Stripe Checkout: the webhook that starts the server may still be on its way.
    const paidReturn =
        typeof window !== 'undefined' &&
        new URLSearchParams(window.location.search).get('paid') === '1';
    useEffect(() => {
        if (flashedCommand) {
            setByoCommand(flashedCommand);
        }
    }, [flashedCommand]);

    const [copied, copy] = useClipboard();
    const { isFavorite, toggleFavorite } = useFavorites();
    const favoriteId = `server:${server.ulid}`;
    const starred = isFavorite(favoriteId);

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
    const [live, setLive] = useState<Record<string, string>>({});
    useEffect(() => setLive({}), [tasks]);

    const [logFile, setLogFile] = useState<string>('nginx_error');
    const [logContent, setLogContent] = useState<string>('');
    const [logLoading, setLogLoading] = useState<boolean>(false);
    const [logError, setLogError] = useState<string | null>(null);

    const [consoleOpen, setConsoleOpen] = useState<boolean>(false);
    const [consoleCmd, setConsoleCmd] = useState<string>('uptime');
    const [consoleOut, setConsoleOut] = useState<string>('');
    const [consoleRunning, setConsoleRunning] = useState<boolean>(false);

    const [snapshotOpen, setSnapshotOpen] = useState<boolean>(false);
    const [snapshotName, setSnapshotName] = useState<string>(
        `${server.name}-${new Date().toISOString().slice(0, 10)}`,
    );
    const [snapshotSubmitting, setSnapshotSubmitting] =
        useState<boolean>(false);

    const settingUp = SETTING_UP.includes(server.status);
    const operating = ['ready', 'offline', 'suspended'].includes(server.status);
    const reloadProps = { only: ['server', 'steps', 'tasks', 'latestMetric'] };

    useLiveEcho<{ taskUlid: string; chunk: string }>(
        `servers.${server.ulid}`,
        '.ServerTaskOutput',
        (event) =>
            setLive((prev) => ({
                ...prev,
                [event.taskUlid]: (prev[event.taskUlid] ?? '') + event.chunk,
            })),
        [server.ulid],
    );
    useLiveEcho<{ status: string }>(
        `servers.${server.ulid}`,
        '.ServerStatusChanged',
        (event) =>
            event.status === 'deleted'
                ? router.visit('/servers', { replace: true })
                : router.reload(reloadProps),
        [server.ulid],
    );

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

    const fetchLog = async (file: string) => {
        setLogLoading(true);
        setLogError(null);
        try {
            const res = await fetch(
                `/servers/${server.ulid}/logs?file=${encodeURIComponent(file)}&lines=200`,
                { headers: { Accept: 'application/json' } },
            );
            const json = (await res.json()) as {
                content?: string;
                error?: string;
            };
            if (!res.ok) {
                setLogError(json.error ?? 'Could not read log file.');
            } else {
                setLogContent(json.content ?? '');
            }
        } catch {
            setLogError('Network error while reading server logs.');
        } finally {
            setLogLoading(false);
        }
    };

    useEffect(() => {
        if (operating && tab === 'logs') {
            void fetchLog(logFile);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [operating, tab, logFile, server.ulid]);

    const runConsole = async (cmdToRun?: string) => {
        const command = (cmdToRun ?? consoleCmd).trim();
        if (!command) {
            return;
        }
        setConsoleRunning(true);
        try {
            const { ok, data: json } = await postJson<{
                output?: string;
                exitCode?: number;
                error?: string;
            }>(`/servers/${server.ulid}/console`, { command });
            const header = `$ ${command}\n`;
            if (!ok) {
                setConsoleOut(
                    (prev) =>
                        `${prev}${prev ? '\n' : ''}${header}Error: ${json.error ?? 'Command failed.'}\n`,
                );
            } else {
                setConsoleOut(
                    (prev) =>
                        `${prev}${prev ? '\n' : ''}${header}${json.output || '(exit ' + (json.exitCode ?? 0) + ')'}\n`,
                );
            }
        } catch {
            setConsoleOut((prev) => `${prev}\n$ ${command}\nNetwork error.\n`);
        } finally {
            setConsoleRunning(false);
        }
    };

    const submitConsole = (e: FormEvent) => {
        e.preventDefault();
        void runConsole();
    };

    const submitSnapshot = (e: FormEvent) => {
        e.preventDefault();
        const trimmed = snapshotName.trim();
        if (!trimmed) {
            return;
        }
        setSnapshotSubmitting(true);
        router.post(
            `/servers/${server.ulid}/snapshots`,
            { name: trimmed },
            {
                preserveScroll: true,
                onSuccess: () => setSnapshotOpen(false),
                onFinish: () => setSnapshotSubmitting(false),
            },
        );
    };

    const deleteSnapshot = (snapshotUlid: string, name: string) => {
        if (confirm(`Remove snapshot record "${name}"?`)) {
            router.delete(`/servers/${server.ulid}/snapshots/${snapshotUlid}`, {
                preserveScroll: true,
            });
        }
    };

    const latestTask = tasks[0];
    const latestOutput = latestTask
        ? latestTask.output + (live[latestTask.ulid] ?? '')
        : '';
    const reachedSubsteps = parseReachedSubsteps(latestOutput);
    const canRecreate =
        can.manage &&
        server.mode !== 'byo' &&
        server.status === 'failed' &&
        server.provisionedAt === null;

    const post = (action: string) =>
        router.post(
            `/servers/${server.ulid}/${action}`,
            {},
            { preserveScroll: true },
        );

    const recreateVm = () => {
        if (
            confirm(
                `Destroy the failed ${server.name} VM at ${server.provider ?? 'the provider'} and provision a brand-new instance from scratch?`,
            )
        ) {
            post('recreate');
        }
    };

    const [destroyOpen, setDestroyOpen] = useState(false);
    const confirmDestroy = () => setDestroyOpen(true);

    const sshCmd = server.ipv4
        ? server.sshPort !== 22
            ? `ssh -p ${server.sshPort} root@${server.ipv4}`
            : `ssh root@${server.ipv4}`
        : null;

    const hourlyFormatted = server.hourlyCost
        ? `$${Number(server.hourlyCost).toFixed(3)}`
        : server.monthlyCost
          ? `$${(Number(server.monthlyCost) / 730).toFixed(3)}`
          : null;

    return (
        <>
            <Head title={server.name} />
            <div className="mx-auto flex w-full max-w-[1440px] flex-1 flex-col gap-6 p-6 lg:p-8">
                <div>
                    <Link
                        href="/servers"
                        className="inline-flex items-center gap-1.5 text-xs font-medium text-muted-foreground transition-colors hover:text-foreground"
                    >
                        <ArrowLeft className="size-3.5" />
                        Back to Servers
                    </Link>
                </div>

                <header className="flex flex-wrap items-start justify-between gap-4">
                    <div className="flex flex-col gap-2.5">
                        <div className="flex items-center gap-2.5">
                            <ServerIcon className="size-6 text-primary" />
                            <h1 className="text-2xl font-bold tracking-tight lg:text-3xl">
                                {server.name}
                            </h1>
                            <button
                                type="button"
                                onClick={() =>
                                    toggleFavorite({
                                        id: favoriteId,
                                        title: server.name,
                                        href: `/servers/${server.ulid}`,
                                        kind: 'server',
                                    })
                                }
                                aria-label={
                                    starred
                                        ? 'Remove from favorites'
                                        : 'Star favorite'
                                }
                                title={
                                    starred
                                        ? 'Remove from favorites'
                                        : 'Add to favorites'
                                }
                                className="rounded-full p-1.5 text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                            >
                                <Star
                                    className={`size-4 ${
                                        starred
                                            ? 'fill-amber-400 text-amber-400'
                                            : ''
                                    }`}
                                />
                            </button>
                        </div>

                        <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                            <span
                                className={`inline-flex items-center rounded-full px-2.5 py-0.5 font-medium ${
                                    server.status === 'ready' &&
                                    server.sshUnreachable
                                        ? 'bg-amber-500/15 text-amber-700 dark:text-amber-400'
                                        : server.status === 'ready'
                                          ? 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-400'
                                          : server.status === 'failed' ||
                                              server.status === 'offline'
                                            ? 'bg-destructive/15 text-destructive'
                                            : 'bg-amber-500/15 text-amber-700 dark:text-amber-400'
                                }`}
                            >
                                <ServerStatusDot
                                    status={
                                        server.status === 'ready' &&
                                        server.sshUnreachable
                                            ? 'connecting'
                                            : server.status
                                    }
                                    label={
                                        server.status === 'ready' &&
                                        !server.sshUnreachable
                                            ? 'Active'
                                            : server.statusLabel
                                    }
                                />
                            </span>

                            {currentTeam ? (
                                <>
                                    <span>·</span>
                                    <span className="inline-flex items-center gap-1 font-medium text-primary">
                                        <FolderGit2 className="size-3.5" />
                                        {currentTeam.name}
                                    </span>
                                </>
                            ) : null}

                            {server.region ? (
                                <>
                                    <span>·</span>
                                    <span className="font-medium text-foreground uppercase">
                                        {server.region}
                                    </span>
                                </>
                            ) : null}

                            {server.size ? (
                                <>
                                    <span>·</span>
                                    <span>{server.size}</span>
                                </>
                            ) : null}

                            <span>·</span>
                            <span>Ubuntu 24.04 (LTS) x64</span>
                        </div>
                    </div>

                    <div className="flex flex-wrap items-center gap-2.5">
                        <Button
                            variant="outline"
                            size="sm"
                            className="rounded-full px-4 font-medium"
                            asChild
                        >
                            <Link href={`/servers/${server.ulid}/tools`}>
                                <Wrench className="mr-1.5 size-3.5" />
                                Server tools
                            </Link>
                        </Button>
                        {can.manage && server.status === 'ready' ? (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                className="rounded-full px-4 font-medium"
                                onClick={() => setConsoleOpen(true)}
                            >
                                <Terminal className="mr-1.5 size-3.5" />
                                Web Console
                            </Button>
                        ) : null}

                        {can.manage || can.operate ? (
                            <DropdownMenu>
                                <DropdownMenuTrigger asChild>
                                    <Button
                                        size="sm"
                                        className="rounded-full px-4 font-medium"
                                    >
                                        Actions
                                        <ChevronDown className="ml-1.5 size-3.5" />
                                    </Button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent
                                    align="end"
                                    className="w-52"
                                >
                                    {can.manage && server.status === 'ready' ? (
                                        <DropdownMenuItem asChild>
                                            <Link
                                                href="/apps/create"
                                                className="cursor-pointer"
                                            >
                                                <Plus className="mr-2 size-4" />
                                                Deploy Application
                                            </Link>
                                        </DropdownMenuItem>
                                    ) : null}
                                    {['ready', 'offline'].includes(
                                        server.status,
                                    ) ? (
                                        <DropdownMenuItem
                                            onClick={() => post('reboot')}
                                            className="cursor-pointer"
                                        >
                                            <RefreshCw className="mr-2 size-4" />
                                            Reboot
                                        </DropdownMenuItem>
                                    ) : null}
                                    {server.mode !== 'byo' &&
                                    server.status === 'ready' ? (
                                        <DropdownMenuItem
                                            onClick={() => post('power-off')}
                                            className="cursor-pointer"
                                        >
                                            <Power className="mr-2 size-4" />
                                            Power Off
                                        </DropdownMenuItem>
                                    ) : null}
                                    {server.mode !== 'byo' &&
                                    server.status === 'offline' ? (
                                        <DropdownMenuItem
                                            onClick={() => post('power-on')}
                                            className="cursor-pointer"
                                        >
                                            <Power className="mr-2 size-4" />
                                            Power On
                                        </DropdownMenuItem>
                                    ) : null}
                                    {can.manage && server.status === 'ready' ? (
                                        <DropdownMenuItem
                                            onClick={() => changeTab('backups')}
                                            className="cursor-pointer"
                                        >
                                            <HardDrive className="mr-2 size-4" />
                                            Enable Backups
                                        </DropdownMenuItem>
                                    ) : null}
                                    {can.manage &&
                                    server.status !== 'deleting' ? (
                                        <>
                                            <DropdownMenuSeparator />
                                            <DropdownMenuItem
                                                onClick={confirmDestroy}
                                                className="cursor-pointer text-destructive focus:text-destructive"
                                            >
                                                <Trash2 className="mr-2 size-4" />
                                                {server.mode === 'byo'
                                                    ? 'Disconnect Server'
                                                    : 'Destroy Server'}
                                            </DropdownMenuItem>
                                        </>
                                    ) : null}
                                </DropdownMenuContent>
                            </DropdownMenu>
                        ) : null}
                    </div>
                </header>

                {errors.server ? <InputError message={errors.server} /> : null}

                {server.status === 'ready' && server.sshUnreachable ? (
                    <div
                        role="alert"
                        className="flex flex-col gap-1 rounded-lg border border-amber-500/40 bg-amber-500/5 p-4"
                    >
                        <p className="font-medium text-amber-700 dark:text-amber-400">
                            SSH unreachable
                        </p>
                        <p className="text-sm">
                            The server is up, but Upentra can't connect to it
                            over SSH on port {server.sshPort}, so deploys, the
                            terminal and files won't work.{' '}
                            {server.sshUnreachable.reason}
                        </p>
                        <Link
                            href={`/servers/${server.ulid}?tab=settings`}
                            className="text-sm font-medium text-primary hover:underline"
                        >
                            Run a connection check
                        </Link>
                    </div>
                ) : null}

                {server.status === 'failed' && server.failureReason ? (
                    <div
                        role="alert"
                        className="flex flex-wrap items-center justify-between gap-4 rounded-lg border border-halt/40 bg-halt/5 p-4"
                    >
                        <div className="space-y-1">
                            <p className="font-medium text-halt">
                                Setup stopped
                            </p>
                            <p className="text-sm">{server.failureReason}</p>
                        </div>
                        {can.manage ? (
                            <div className="flex flex-wrap items-center gap-2">
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={() => post('retry')}
                                >
                                    Retry step
                                </Button>
                                {canRecreate ? (
                                    <Button size="sm" onClick={recreateVm}>
                                        <RotateCcw className="mr-1.5 size-3.5" />
                                        Recreate VM
                                    </Button>
                                ) : null}
                            </div>
                        ) : null}
                    </div>
                ) : null}

                {server.awaitingPayment ? (
                    <section
                        aria-labelledby="payment"
                        className="flex flex-col gap-3 rounded-lg border border-signal/30 bg-signal/[0.03] p-5"
                    >
                        <h2 id="payment" className="text-base font-semibold">
                            {paidReturn
                                ? 'Confirming your payment…'
                                : 'Complete payment to create this server'}
                        </h2>
                        <p className="text-muted-foreground">
                            {paidReturn
                                ? 'Stripe is confirming the payment. Setup starts on its own as soon as it does; this page updates by itself.'
                                : `This managed server costs ${server.priceMonthly ? `$${server.priceMonthly}` : "its plan's price"} a month, billed on its own. We create it as soon as the first payment goes through.`}
                        </p>
                        <div className="flex flex-wrap gap-2">
                            <Button
                                size="sm"
                                variant={paidReturn ? 'outline' : 'default'}
                                onClick={() =>
                                    router.post(
                                        `/servers/${server.ulid}/checkout`,
                                    )
                                }
                            >
                                {paidReturn
                                    ? 'Open payment again'
                                    : 'Continue to payment'}
                            </Button>
                        </div>
                    </section>
                ) : null}

                {server.mode === 'byo' && server.status === 'pending' ? (
                    <section
                        aria-labelledby="connect"
                        className="flex flex-col gap-3 rounded-lg border bg-card p-5"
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
                                <code className="min-w-0 flex-1 truncate rounded-md border bg-muted px-3 py-2 text-xs">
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
                                    <code className="block rounded-md border bg-muted px-3 py-2 text-xs break-all">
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
                        className="rounded-lg border border-halt/40 bg-halt/5 p-4"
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

                {/* OVERVIEW TAB (DigitalOcean two-column card layout) */}
                {operating && tab === 'overview' ? (
                    <div
                        id="server-panel"
                        role="tabpanel"
                        aria-labelledby="tab-overview"
                        className="grid items-start gap-6 lg:grid-cols-[1.15fr_1fr]"
                    >
                        {/* LEFT COLUMN */}
                        <div className="flex flex-col gap-6">
                            {/* Insights (last hour) */}
                            <section className="rounded-xl border bg-card p-6 shadow-2xs">
                                <h2 className="text-base font-semibold">
                                    Insights (last hour)
                                </h2>
                                <div className="mt-5 grid grid-cols-3 gap-4 border-b pb-5">
                                    <div>
                                        <div className="text-xs text-muted-foreground">
                                            CPU usage
                                        </div>
                                        <div className="mt-1.5 text-lg font-medium tabular-nums">
                                            {latestMetric
                                                ? `${latestMetric.cpuPercent.toFixed(2)}%`
                                                : '—'}
                                        </div>
                                    </div>
                                    <div>
                                        <div className="text-xs text-muted-foreground">
                                            Memory
                                        </div>
                                        <div className="mt-1.5 text-lg font-medium tabular-nums">
                                            {latestMetric
                                                ? percent(
                                                      latestMetric.memoryUsedMb,
                                                      latestMetric.memoryTotalMb,
                                                  )
                                                : '—'}
                                        </div>
                                    </div>
                                    <div>
                                        <div className="text-xs text-muted-foreground">
                                            Disk
                                        </div>
                                        <div className="mt-1.5 text-lg font-medium tabular-nums">
                                            {latestMetric
                                                ? percent(
                                                      latestMetric.diskUsedGb,
                                                      latestMetric.diskTotalGb,
                                                  )
                                                : '—'}
                                        </div>
                                    </div>
                                </div>
                                <div className="mt-4">
                                    <button
                                        type="button"
                                        onClick={() => changeTab('insights')}
                                        className="text-xs font-medium text-primary hover:underline"
                                    >
                                        View full insights
                                    </button>
                                </div>
                            </section>

                            {/* Total Droplet / Server Cost */}
                            <section className="rounded-xl border bg-card p-6 shadow-2xs">
                                <h2 className="text-base font-semibold">
                                    Total Server Cost
                                </h2>
                                <div className="mt-4">
                                    <div className="text-2xl font-bold tracking-tight">
                                        {server.monthlyCost
                                            ? `$${server.monthlyCost} / month`
                                            : 'BYO / Self-billed'}
                                    </div>
                                    {hourlyFormatted ? (
                                        <p className="mt-1 text-xs leading-relaxed text-muted-foreground">
                                            <span className="font-medium text-foreground">
                                                {hourlyFormatted} / hour
                                            </span>{' '}
                                            This is an estimation based on
                                            current configuration, you can see
                                            the{' '}
                                            {currentTeam ? (
                                                <Link
                                                    href={`/teams/${currentTeam.ulid}/billing`}
                                                    className="text-primary hover:underline"
                                                >
                                                    cost to date in billing ↗
                                                </Link>
                                            ) : (
                                                'cost to date in billing'
                                            )}
                                        </p>
                                    ) : null}
                                </div>

                                <details className="group mt-5 border-t pt-4 text-sm">
                                    <summary className="flex cursor-pointer list-none items-center gap-1.5 text-xs font-medium text-muted-foreground hover:text-foreground">
                                        <ChevronRight className="size-3.5 transition-transform group-open:rotate-90" />
                                        Configuration details
                                    </summary>
                                    <dl className="mt-3 grid grid-cols-2 gap-y-2 text-xs">
                                        <dt className="text-muted-foreground">
                                            Provider
                                        </dt>
                                        <dd className="font-medium">
                                            {server.provider ??
                                                server.modeLabel}
                                        </dd>
                                        <dt className="text-muted-foreground">
                                            Region
                                        </dt>
                                        <dd className="font-medium uppercase">
                                            {server.region ?? '—'}
                                        </dd>
                                        <dt className="text-muted-foreground">
                                            Size slug
                                        </dt>
                                        <dd className="font-mono">
                                            {server.size ?? '—'}
                                        </dd>
                                        <dt className="text-muted-foreground">
                                            SSH Port
                                        </dt>
                                        <dd>
                                            <SshPortSetting
                                                serverUlid={server.ulid}
                                                sshPort={server.sshPort}
                                                sshdPorts={server.sshdPorts}
                                                canManage={can.manage}
                                            />
                                        </dd>
                                        <dt className="text-muted-foreground">
                                            Provisioned
                                        </dt>
                                        <dd>
                                            {server.provisionedAt
                                                ? new Date(
                                                      server.provisionedAt,
                                                  ).toLocaleDateString()
                                                : '—'}
                                        </dd>
                                    </dl>
                                </details>
                            </section>

                            {/* Automated Backups */}
                            <section className="rounded-xl border bg-card p-6 shadow-2xs">
                                <h2 className="text-base font-semibold">
                                    Automated Backups
                                </h2>
                                <p className="mt-2 text-xs leading-relaxed text-muted-foreground">
                                    Reduce the stress of failure with automated
                                    server and database backups to S3,
                                    Cloudflare R2, or Backblaze B2. They can be
                                    used for restoring lost or corrupt data.
                                </p>
                                <div className="mt-4">
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        className="rounded-full border-primary/50 text-primary hover:bg-primary/5 hover:text-primary"
                                        asChild
                                    >
                                        <Link href="/backups">
                                            Setup Automated Backups
                                        </Link>
                                    </Button>
                                </div>
                            </section>

                            {/* Services */}
                            {server.hasAgent ? (
                                <section className="rounded-xl border bg-card p-6 shadow-2xs">
                                    <ServiceStatus
                                        services={server.serviceStatus}
                                        canUpdateAgent={
                                            can.manage &&
                                            server.status === 'ready'
                                        }
                                        onUpdateAgent={() => post('agent')}
                                        canManage={
                                            (can.manage ||
                                                can.operate === true) &&
                                            server.status === 'ready'
                                        }
                                        onRestartService={(svc) =>
                                            post(`services/${svc}/restart`)
                                        }
                                    />
                                </section>
                            ) : null}
                        </div>

                        {/* RIGHT COLUMN */}
                        <div className="flex flex-col gap-6">
                            {/* Connection Details */}
                            <section className="rounded-xl border bg-card p-6 shadow-2xs">
                                <h2 className="text-base font-semibold">
                                    Connection Details
                                </h2>
                                <div className="mt-4 space-y-4">
                                    {server.ipv4 ? (
                                        <CopyField
                                            label="Public IPv4"
                                            value={server.ipv4}
                                            copied={copied}
                                            onCopy={copy}
                                        />
                                    ) : null}
                                    {sshCmd ? (
                                        <CopyField
                                            label="SSH Command"
                                            value={sshCmd}
                                            copied={copied}
                                            onCopy={copy}
                                        />
                                    ) : null}
                                    {server.ipv6 ? (
                                        <CopyField
                                            label="Public IPv6"
                                            value={server.ipv6}
                                            copied={copied}
                                            onCopy={copy}
                                        />
                                    ) : null}

                                    <div className="flex items-start gap-2.5 rounded-lg bg-primary/5 px-3.5 py-3 text-xs text-muted-foreground">
                                        <Info className="mt-0.5 size-4 shrink-0 text-primary" />
                                        <span>
                                            Having trouble connecting?{' '}
                                            {can.manage &&
                                            server.status === 'ready' ? (
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setConsoleOpen(true)
                                                    }
                                                    className="font-medium text-primary hover:underline"
                                                >
                                                    Open the Web Console
                                                </button>
                                            ) : (
                                                'Verify port 22 is reachable'
                                            )}{' '}
                                            or check{' '}
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    changeTab('networking')
                                                }
                                                className="font-medium text-primary hover:underline"
                                            >
                                                Networking settings
                                            </button>
                                            .
                                        </span>
                                    </div>
                                </div>

                                <details className="group mt-5 border-t pt-4">
                                    <summary className="flex cursor-pointer list-none items-center gap-2 text-xs font-medium text-foreground">
                                        <ChevronRight className="size-3.5 text-muted-foreground transition-transform group-open:rotate-90" />
                                        <div>
                                            <div>
                                                Applications on this Server (
                                                {apps.length})
                                            </div>
                                            <div className="font-normal text-muted-foreground">
                                                Deploy Git repositories or
                                                one-click Marketplace apps
                                            </div>
                                        </div>
                                    </summary>
                                    <div className="mt-3 space-y-2 pl-5">
                                        {apps.length === 0 ? (
                                            <p className="text-xs text-muted-foreground">
                                                No applications deployed yet.{' '}
                                                <Link
                                                    href="/apps/create"
                                                    className="font-medium text-primary hover:underline"
                                                >
                                                    Deploy first app →
                                                </Link>
                                            </p>
                                        ) : (
                                            <ul className="divide-y rounded-md border">
                                                {apps.map((a) => (
                                                    <li
                                                        key={a.ulid}
                                                        className="flex items-center justify-between px-3 py-2 text-xs"
                                                    >
                                                        <Link
                                                            href={`/apps/${a.ulid}`}
                                                            className="font-medium text-primary hover:underline"
                                                        >
                                                            {a.name}
                                                        </Link>
                                                        <span className="text-muted-foreground">
                                                            {a.typeLabel}
                                                        </span>
                                                    </li>
                                                ))}
                                            </ul>
                                        )}
                                    </div>
                                </details>
                            </section>

                            {/* Activity Card */}
                            <section className="rounded-xl border bg-card p-6 shadow-2xs">
                                <h2 className="text-base font-semibold">
                                    Activity
                                </h2>
                                {tasks.length === 0 ? (
                                    <p className="mt-3 text-xs text-muted-foreground">
                                        No recorded server tasks yet.
                                    </p>
                                ) : (
                                    <ul className="mt-4 divide-y">
                                        {tasks.slice(0, 4).map((task) => (
                                            <li
                                                key={task.ulid}
                                                className="flex items-center justify-between gap-3 py-2.5 text-xs first:pt-0 last:pb-0"
                                            >
                                                <span className="inline-flex items-center gap-2 font-medium">
                                                    <ActivityIcon className="size-3.5 text-muted-foreground" />
                                                    {task.name}
                                                </span>
                                                <span className="text-muted-foreground">
                                                    {relativeTime(
                                                        task.startedAt,
                                                    )}
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                                <div className="mt-4 border-t pt-3">
                                    <button
                                        type="button"
                                        onClick={() => changeTab('activity')}
                                        className="text-xs font-medium text-primary hover:underline"
                                    >
                                        See all activities
                                    </button>
                                </div>
                            </section>
                        </div>
                    </div>
                ) : null}

                {/* INSIGHTS TAB */}
                {operating && tab === 'insights' ? (
                    <div
                        id="server-panel"
                        role="tabpanel"
                        aria-labelledby="tab-insights"
                        className="flex flex-col gap-6"
                    >
                        <ServerHealth serverUlid={server.ulid} />
                        {server.hasAgent ? (
                            <ServerMetrics serverUlid={server.ulid} />
                        ) : (
                            <div className="rounded-xl border bg-card p-6 text-sm text-muted-foreground">
                                Waiting for the Upentra metrics agent to report
                                its first data point (every 30 seconds).
                            </div>
                        )}
                    </div>
                ) : null}

                {/* NETWORKING TAB */}
                {operating && tab === 'networking' ? (
                    <div
                        id="server-panel"
                        role="tabpanel"
                        aria-labelledby="tab-networking"
                        className="grid gap-6 lg:grid-cols-2"
                    >
                        <section className="rounded-xl border bg-card p-6">
                            <h2 className="flex items-center gap-2 text-base font-semibold">
                                <Globe className="size-4 text-primary" />
                                Public Network
                            </h2>
                            <div className="mt-4 space-y-4">
                                {server.ipv4 ? (
                                    <CopyField
                                        label="IPv4 Address"
                                        value={server.ipv4}
                                        copied={copied}
                                        onCopy={copy}
                                    />
                                ) : null}
                                {server.ipv6 ? (
                                    <CopyField
                                        label="IPv6 Address"
                                        value={server.ipv6}
                                        copied={copied}
                                        onCopy={copy}
                                    />
                                ) : null}
                            </div>
                        </section>

                        <section className="rounded-xl border bg-card p-6">
                            <h2 className="flex items-center gap-2 text-base font-semibold">
                                <Shield className="size-4 text-primary" />
                                UFW Firewall Rules
                            </h2>
                            <p className="mt-1 text-xs text-muted-foreground">
                                Configured automatically during Ubuntu 24.04
                                provisioning.
                            </p>
                            <table className="mt-4 w-full text-xs">
                                <thead className="border-b text-left text-muted-foreground">
                                    <tr>
                                        <th className="py-2 font-medium">
                                            Port
                                        </th>
                                        <th className="py-2 font-medium">
                                            Protocol
                                        </th>
                                        <th className="py-2 font-medium">
                                            Action
                                        </th>
                                        <th className="py-2 font-medium">
                                            Purpose
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    <tr>
                                        <td className="py-2 font-mono">
                                            {server.sshPort}
                                        </td>
                                        <td className="py-2">TCP</td>
                                        <td className="py-2 text-live">
                                            ALLOW
                                        </td>
                                        <td className="py-2 text-muted-foreground">
                                            SSH (Key-only)
                                        </td>
                                    </tr>
                                    <tr>
                                        <td className="py-2 font-mono">80</td>
                                        <td className="py-2">TCP</td>
                                        <td className="py-2 text-live">
                                            ALLOW
                                        </td>
                                        <td className="py-2 text-muted-foreground">
                                            HTTP &amp; ACME Challenge
                                        </td>
                                    </tr>
                                    <tr>
                                        <td className="py-2 font-mono">443</td>
                                        <td className="py-2">TCP</td>
                                        <td className="py-2 text-live">
                                            ALLOW
                                        </td>
                                        <td className="py-2 text-muted-foreground">
                                            HTTPS (TLS 1.2 / 1.3)
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </section>
                    </div>
                ) : null}

                {/* DATABASES TAB */}
                {operating && tab === 'databases' ? (
                    <div
                        id="server-panel"
                        role="tabpanel"
                        aria-labelledby="tab-databases"
                    >
                        <DatabasesPanel
                            serverUlid={server.ulid}
                            serverName={server.name}
                            serverIpv4={server.ipv4}
                            serverSshPort={server.sshPort}
                            apps={apps}
                            databases={databases}
                            users={databaseUsers}
                            postgresInstalled={server.postgresInstalled}
                            canManage={
                                can.manageDatabases && server.status === 'ready'
                            }
                            password={dbPassword}
                            quota={databaseQuota}
                        />
                    </div>
                ) : null}

                {/* BACKUPS & SNAPSHOTS TAB (DigitalOcean illustrated banner design) */}
                {operating && tab === 'backups' ? (
                    <div
                        id="server-panel"
                        role="tabpanel"
                        aria-labelledby="tab-backups"
                        className="flex flex-col gap-6"
                    >
                        {/* Banner 1: Automated Backups */}
                        <section className="overflow-hidden rounded-xl border bg-card shadow-2xs">
                            <div className="flex items-center justify-between gap-6">
                                <div className="max-w-2xl p-6 lg:p-8">
                                    <h2 className="text-base font-bold text-foreground">
                                        Reduce the stress of failure with
                                        Automated Backups
                                    </h2>
                                    <p className="mt-2.5 text-sm leading-relaxed text-muted-foreground">
                                        They can be used for restoring lost or
                                        corrupt data and creating new Servers,
                                        without having to worry about scheduling
                                        or managing.
                                    </p>
                                    <div className="mt-5">
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            className="rounded-full border-primary px-5 font-semibold text-primary hover:bg-primary/5 hover:text-primary"
                                            asChild
                                        >
                                            <Link href="/backups">
                                                Setup Automated Backups
                                            </Link>
                                        </Button>
                                    </div>
                                </div>
                                <AutomatedBackupsArtwork />
                            </div>

                            {backupSchedules.length > 0 ? (
                                <div className="border-t bg-muted/20 px-6 py-4 lg:px-8">
                                    <div className="mb-2.5 text-xs font-semibold tracking-wider text-muted-foreground uppercase">
                                        Active Backup Schedules (
                                        {backupSchedules.length})
                                    </div>
                                    <ul className="divide-y rounded-lg border bg-card">
                                        {backupSchedules.map((bs) => (
                                            <li
                                                key={bs.ulid}
                                                className="flex flex-wrap items-center justify-between gap-3 px-4 py-2.5 text-xs"
                                            >
                                                <div className="flex items-center gap-2.5">
                                                    <StatusDot
                                                        status="ready"
                                                        label={
                                                            bs.frequency
                                                                .charAt(0)
                                                                .toUpperCase() +
                                                            bs.frequency.slice(
                                                                1,
                                                            )
                                                        }
                                                    />
                                                    <span className="text-muted-foreground">
                                                        →
                                                    </span>
                                                    <span className="font-medium">
                                                        {bs.destinationName}
                                                    </span>
                                                </div>
                                                <div className="flex items-center gap-4 text-muted-foreground">
                                                    <span>
                                                        Retention:{' '}
                                                        {bs.retentionDays}d
                                                    </span>
                                                    <span>
                                                        {bs.lastRunAt
                                                            ? `Last run ${relativeTime(bs.lastRunAt)}`
                                                            : 'Scheduled'}
                                                    </span>
                                                </div>
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            ) : null}
                        </section>

                        {/* Banner 2: On-Demand Snapshots */}
                        <section className="overflow-hidden rounded-xl border bg-card shadow-2xs">
                            <div className="flex items-center justify-between gap-6">
                                <div className="max-w-2xl p-6 lg:p-8">
                                    <h2 className="text-base font-bold text-foreground">
                                        About to make a change? Take a snapshot!
                                    </h2>
                                    <p className="mt-2.5 text-sm leading-relaxed text-muted-foreground">
                                        Snapshots are on-demand backups that you
                                        can take whenever you want. They can be
                                        a great way to restore a recent change
                                        that went off the rails.
                                    </p>
                                    <div className="mt-5">
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            disabled={
                                                !can.manage ||
                                                server.status !== 'ready'
                                            }
                                            onClick={() => {
                                                setSnapshotName(
                                                    `${server.name}-${new Date().toISOString().slice(0, 10)}`,
                                                );
                                                setSnapshotOpen(true);
                                            }}
                                            className="rounded-full border-primary px-5 font-semibold text-primary hover:bg-primary/5 hover:text-primary"
                                        >
                                            Take a Snapshot
                                        </Button>
                                    </div>
                                    {errors.snapshot ? (
                                        <InputError
                                            message={errors.snapshot}
                                            className="mt-3"
                                        />
                                    ) : null}
                                </div>
                                <SnapshotsArtwork />
                            </div>

                            {snapshots.length > 0 ? (
                                <div className="border-t bg-muted/20 px-6 py-4 lg:px-8">
                                    <div className="mb-2.5 text-xs font-semibold tracking-wider text-muted-foreground uppercase">
                                        Snapshots ({snapshots.length})
                                    </div>
                                    <div className="overflow-hidden rounded-lg border bg-card">
                                        <table className="w-full text-xs">
                                            <thead className="border-b bg-muted/30 text-left text-muted-foreground">
                                                <tr>
                                                    <th className="px-4 py-2.5 font-medium">
                                                        Name
                                                    </th>
                                                    <th className="px-4 py-2.5 font-medium">
                                                        Status
                                                    </th>
                                                    <th className="px-4 py-2.5 font-medium">
                                                        Created
                                                    </th>
                                                    {can.manage ? (
                                                        <th className="px-4 py-2.5 text-right font-medium">
                                                            Actions
                                                        </th>
                                                    ) : null}
                                                </tr>
                                            </thead>
                                            <tbody className="divide-y">
                                                {snapshots.map((sn) => (
                                                    <tr key={sn.ulid}>
                                                        <td className="px-4 py-3 font-medium">
                                                            {sn.name}
                                                        </td>
                                                        <td className="px-4 py-3">
                                                            <StatusDot
                                                                status={
                                                                    sn.status ===
                                                                    'completed'
                                                                        ? 'ready'
                                                                        : sn.status ===
                                                                            'failed'
                                                                          ? 'failed'
                                                                          : 'running'
                                                                }
                                                                label={
                                                                    sn.status ===
                                                                    'completed'
                                                                        ? 'Available'
                                                                        : sn.status
                                                                }
                                                                className="text-xs"
                                                            />
                                                        </td>
                                                        <td className="px-4 py-3 text-muted-foreground">
                                                            {relativeTime(
                                                                sn.createdAt,
                                                            )}
                                                        </td>
                                                        {can.manage ? (
                                                            <td className="px-4 py-3 text-right">
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        deleteSnapshot(
                                                                            sn.ulid,
                                                                            sn.name,
                                                                        )
                                                                    }
                                                                    className="inline-flex items-center gap-1 text-destructive hover:underline"
                                                                >
                                                                    <Trash2 className="size-3.5" />
                                                                    Delete
                                                                </button>
                                                            </td>
                                                        ) : null}
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            ) : null}
                        </section>
                    </div>
                ) : null}

                {/* CRON TAB */}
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
                            apps={cronApps}
                        />
                    </div>
                ) : null}

                {/* WORKERS TAB */}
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

                {/* LOGS TAB */}
                {operating && tab === 'logs' ? (
                    <div
                        id="server-panel"
                        role="tabpanel"
                        aria-labelledby="tab-logs"
                        className="flex flex-col gap-4"
                    >
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <div className="flex items-center gap-2">
                                <select
                                    aria-label="Log file"
                                    value={logFile}
                                    onChange={(e) => setLogFile(e.target.value)}
                                    className="h-9 rounded-md border border-input bg-card px-3 text-sm"
                                >
                                    {LOG_FILES.map((lf) => (
                                        <option key={lf.value} value={lf.value}>
                                            {lf.label}
                                        </option>
                                    ))}
                                </select>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    disabled={logLoading}
                                    onClick={() => void fetchLog(logFile)}
                                >
                                    <RefreshCw
                                        className={`mr-1.5 size-3.5 ${logLoading ? 'animate-spin' : ''}`}
                                    />
                                    Refresh
                                </Button>
                            </div>
                        </div>
                        {logError ? (
                            <InputError message={logError} />
                        ) : (
                            <TaskLog
                                title={
                                    LOG_FILES.find((l) => l.value === logFile)
                                        ?.label ?? 'Server log'
                                }
                                output={
                                    logLoading && logContent === ''
                                        ? 'Loading log…'
                                        : logContent || '(empty)'
                                }
                                live={false}
                            />
                        )}
                    </div>
                ) : null}

                {/* ACTIVITY TAB */}
                {operating && tab === 'activity' ? (
                    <div
                        id="server-panel"
                        role="tabpanel"
                        aria-labelledby="tab-activity"
                        className="grid gap-6 lg:grid-cols-[18rem_1fr]"
                    >
                        <ul className="flex flex-col divide-y self-start rounded-xl border bg-card">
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
                                        className="flex w-full flex-col items-start px-3 py-2.5 text-left hover:bg-accent aria-pressed:bg-accent"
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
                                                ? ` · ${relativeTime(task.startedAt)}`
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

                {/* SETTINGS TAB */}
                {operating && tab === 'settings' ? (
                    <div
                        id="server-panel"
                        role="tabpanel"
                        aria-labelledby="tab-settings"
                        className="flex max-w-3xl flex-col gap-6"
                    >
                        <section className="flex flex-wrap items-start justify-between gap-4 rounded-xl border bg-card p-6">
                            <div>
                                <h2 className="text-base font-semibold">
                                    SSH port
                                </h2>
                                <p className="mt-1 max-w-md text-xs text-muted-foreground">
                                    The port Upentra connects to for deploys,
                                    the terminal and files. Change it here if
                                    you move SSH to another port on the server.
                                </p>
                            </div>
                            <SshPortSetting
                                serverUlid={server.ulid}
                                sshPort={server.sshPort}
                                sshdPorts={server.sshdPorts}
                                canManage={can.manage}
                            />
                        </section>

                        <ConnectionCheck
                            serverUlid={server.ulid}
                            canManage={can.manage}
                        />

                        <section className="flex flex-wrap items-center justify-between gap-4 rounded-xl border bg-card p-6">
                            <div>
                                <h2 className="text-base font-semibold">
                                    Power Cycle
                                </h2>
                                <p className="mt-1 text-xs text-muted-foreground">
                                    Reboot or power off this server cleanly.
                                </p>
                            </div>
                            {can.manage ? (
                                <div className="flex gap-2">
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() => post('reboot')}
                                    >
                                        Reboot
                                    </Button>
                                    {server.mode !== 'byo' &&
                                    server.status === 'ready' ? (
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={() => post('power-off')}
                                        >
                                            Power Off
                                        </Button>
                                    ) : null}
                                </div>
                            ) : null}
                        </section>

                        <section className="flex flex-wrap items-center justify-between gap-4 rounded-xl border border-destructive/40 bg-destructive/5 p-6">
                            <div>
                                <h2 className="text-base font-semibold text-destructive">
                                    {server.mode === 'byo'
                                        ? 'Disconnect Server'
                                        : 'Destroy Server'}
                                </h2>
                                <p className="mt-1 text-xs text-muted-foreground">
                                    {server.mode === 'byo'
                                        ? 'Removes the Upentra agent and SSH access without deleting data on the machine.'
                                        : `Permanently destroys ${server.name} and all data at ${server.provider ?? 'the provider'}.`}
                                </p>
                            </div>
                            {can.manage ? (
                                <Button
                                    variant="destructive"
                                    size="sm"
                                    onClick={confirmDestroy}
                                >
                                    {server.mode === 'byo'
                                        ? 'Disconnect'
                                        : 'Destroy Server'}
                                </Button>
                            ) : null}
                        </section>
                    </div>
                ) : null}

                {/* PROVISIONING / FAILED VIEW (when !operating) */}
                {!operating ? (
                    <div className="grid gap-8 lg:grid-cols-[18rem_1fr]">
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
                                canRecreate={canRecreate}
                                onRecreate={recreateVm}
                            />
                        </section>
                        <section
                            aria-labelledby="activity"
                            className="flex min-w-0 flex-col gap-4"
                        >
                            <h2
                                id="activity"
                                className="text-base font-semibold"
                            >
                                {latestTask ? latestTask.name : 'Activity'}
                            </h2>
                            {reachedSubsteps.length > 0 ? (
                                <div className="flex flex-wrap gap-1.5 rounded-lg border bg-card p-3">
                                    {STACK_SUBSTEPS.map((sub, idx) => {
                                        const pos = reachedSubsteps.indexOf(
                                            sub.key,
                                        );
                                        const isLast =
                                            pos !== -1 &&
                                            pos === reachedSubsteps.length - 1;
                                        const isRunning =
                                            isLast &&
                                            latestTask?.status === 'running';
                                        const isFailed =
                                            isLast &&
                                            latestTask?.status === 'failed';
                                        const isDone =
                                            pos !== -1 &&
                                            !isRunning &&
                                            !isFailed;

                                        return (
                                            <span
                                                key={sub.key}
                                                className={`inline-flex items-center gap-1.5 rounded-md border px-2 py-1 text-xs ${
                                                    isDone
                                                        ? 'border-live/40 bg-live/10 text-live'
                                                        : isRunning
                                                          ? 'border-caution/50 bg-caution/10 font-medium text-caution'
                                                          : isFailed
                                                            ? 'border-halt/50 bg-halt/10 font-medium text-halt'
                                                            : 'text-muted-foreground opacity-60'
                                                }`}
                                            >
                                                <span className="font-mono text-[10px] opacity-70">
                                                    {idx + 1}
                                                </span>
                                                {sub.label}
                                            </span>
                                        );
                                    })}
                                </div>
                            ) : null}
                            {latestTask ? (
                                <TaskLog
                                    title={latestTask.name}
                                    output={latestOutput}
                                    live={latestTask.status === 'running'}
                                />
                            ) : (
                                <p className="text-muted-foreground">
                                    Output from the server appears here once
                                    setup starts.
                                </p>
                            )}
                        </section>
                    </div>
                ) : null}
            </div>

            {/* TAKE A SNAPSHOT MODAL */}
            <Dialog open={snapshotOpen} onOpenChange={setSnapshotOpen}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Take a Snapshot</DialogTitle>
                        <DialogDescription>
                            Create an on-demand snapshot of {server.name}. For
                            cloud droplets/VMs, this triggers a provider-level
                            image snapshot.
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        onSubmit={submitSnapshot}
                        className="flex flex-col gap-4"
                    >
                        <div className="space-y-2">
                            <Label htmlFor="snapshot-name">Snapshot name</Label>
                            <Input
                                id="snapshot-name"
                                value={snapshotName}
                                onChange={(e) =>
                                    setSnapshotName(e.target.value)
                                }
                                placeholder={`${server.name}-snapshot`}
                                maxLength={120}
                                required
                            />
                            {errors.name || errors.snapshot ? (
                                <InputError
                                    message={errors.name ?? errors.snapshot}
                                />
                            ) : null}
                        </div>
                        <div className="flex justify-end gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setSnapshotOpen(false)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                disabled={
                                    snapshotSubmitting ||
                                    snapshotName.trim() === ''
                                }
                            >
                                {snapshotSubmitting
                                    ? 'Creating…'
                                    : 'Take Snapshot'}
                            </Button>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>

            {/* INTERACTIVE WEB CONSOLE MODAL */}
            <Dialog open={consoleOpen} onOpenChange={setConsoleOpen}>
                <DialogContent className="sm:max-w-3xl">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2 font-mono text-base">
                            <Terminal className="size-4 text-primary" />
                            root@{server.name} ({server.ipv4})
                        </DialogTitle>
                        <DialogDescription>
                            Run non-interactive commands over SSH directly on{' '}
                            {server.name}.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="flex flex-wrap gap-1.5">
                        {CONSOLE_PRESETS.map((preset) => (
                            <Button
                                key={preset.cmd}
                                type="button"
                                variant="outline"
                                size="sm"
                                className="h-7 text-xs"
                                disabled={consoleRunning}
                                onClick={() => {
                                    setConsoleCmd(preset.cmd);
                                    void runConsole(preset.cmd);
                                }}
                            >
                                {preset.label}
                            </Button>
                        ))}
                    </div>

                    <pre className="h-72 overflow-auto rounded-lg border bg-[#0d1117] p-4 font-mono text-xs text-slate-200">
                        {consoleOut ||
                            '# Connected to ' +
                                server.name +
                                '. Select a preset above or enter a command below.\n'}
                    </pre>

                    <form onSubmit={submitConsole} className="flex gap-2">
                        <Input
                            value={consoleCmd}
                            onChange={(e) => setConsoleCmd(e.target.value)}
                            placeholder="Enter command (e.g. docker ps, df -h, systemctl status nginx)"
                            className="font-mono text-xs"
                            disabled={consoleRunning}
                        />
                        <Button type="submit" disabled={consoleRunning}>
                            {consoleRunning ? 'Running…' : 'Run'}
                        </Button>
                    </form>
                </DialogContent>
            </Dialog>

            <DestroyServerDialog
                server={destroyOpen ? server : null}
                apps={apps}
                onClose={() => setDestroyOpen(false)}
            />
        </>
    );
}
