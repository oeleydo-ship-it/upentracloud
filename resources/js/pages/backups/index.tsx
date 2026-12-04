import { Form, Head, Link, router, useForm } from '@inertiajs/react';
import {
    Camera,
    Cloud,
    Database,
    HardDrive,
    Play,
    RotateCcw,
    Server as ServerIcon,
    Trash2,
} from 'lucide-react';
import { type FormEvent, useEffect, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { EmptyState } from '@/components/upentra/empty-state';
import { PlanLimitAlert } from '@/components/upentra/plan-limit-alert';
import { RestoreSnapshotDialog } from '@/components/upentra/restore-snapshot-dialog';
import type { QuotaStatus } from '@/components/upentra/plan-limit-alert';
import { type Status, StatusDot } from '@/components/upentra/status-dot';
import { cn } from '@/lib/utils';

type Destination = {
    ulid: string;
    name: string;
    driver: string;
    bucket: string;
    region: string | null;
    endpoint?: string | null;
};

type Schedule = {
    ulid: string;
    destinationName: string;
    serverName: string;
    databaseName: string | null;
    frequency: string;
    retentionDays: number;
    isActive: boolean;
    encrypt: boolean;
    kind: 'database' | 'files';
    lastRunAt: string | null;
};

type BackupRow = {
    ulid: string;
    status: string;
    destinationName: string;
    serverName: string;
    databaseName: string | null;
    storagePath: string | null;
    sizeBytes: number | null;
    kind: 'database' | 'files';
    encrypted: boolean;
    checksum: string | null;
    verifiedAt: string | null;
    failureReason: string | null;
    finishedAt: string | null;
    restoreStatus: 'queued' | 'running' | 'completed' | 'failed' | null;
    restoreMessage: string | null;
    canRestore: boolean;
    createdAt: string;
};

function formatBytes(bytes: number | null): string {
    if (bytes === null) {
        return '—';
    }
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    let value = bytes;
    let unit = 0;
    while (value >= 1024 && unit < units.length - 1) {
        value /= 1024;
        unit++;
    }
    return `${value.toFixed(unit === 0 ? 0 : 1)} ${units[unit]}`;
}

type SnapshotRow = {
    ulid: string;
    name: string;
    status: string;
    serverUlid: string;
    serverName: string;
    provider: string;
    canRestore: boolean;
    replacesDisk: boolean;
    createdAt: string;
};

type ServerOption = {
    ulid: string;
    name: string;
    mode?: string;
    provider?: string;
    ipv4?: string | null;
};

type Tab = 'snapshots' | 'schedules' | 'destinations';

/** What the team's plan allows for new schedules; existing ones keep running. */
type BackupRules = {
    maxRetentionDays: number | null;
    hourly: boolean;
    hourlyMessage: string | null;
    quota: QuotaStatus;
};

const RETENTION_DAYS = [7, 14, 30, 90];

function backupDot(status: string): Status {
    switch (status) {
        case 'completed':
            return 'ready';
        case 'running':
            return 'running';
        case 'failed':
            return 'failed';
        default:
            return 'pending';
    }
}

export default function BackupsIndex({
    destinations,
    schedules,
    backups,
    snapshots = [],
    servers,
    databases,
    backupRules = null,
}: {
    destinations: Destination[];
    schedules: Schedule[];
    backups: BackupRow[];
    snapshots?: SnapshotRow[];
    servers: ServerOption[];
    databases: Array<{
        ulid: string;
        name: string;
        serverUlid?: string | null;
    }>;
    backupRules?: BackupRules | null;
}) {
    const [scheduleServer, setScheduleServer] = useState<string>(
        servers[0]?.ulid ?? '',
    );
    const [actionError, setActionError] = useState<string | null>(null);
    const [encrypt, setEncrypt] = useState(true);
    const busy = backups.some(
        (b) =>
            b.status === 'pending' ||
            b.status === 'running' ||
            b.restoreStatus === 'queued' ||
            b.restoreStatus === 'running',
    );

    // Backups and restores run in the queue; refresh their rows until they finish.
    useEffect(() => {
        if (!busy) {
            return;
        }
        const timer = window.setInterval(
            () => router.reload({ only: ['backups'] }),
            5000,
        );
        return () => window.clearInterval(timer);
    }, [busy]);

    const postAction = (url: string) => {
        setActionError(null);
        router.post(
            url,
            {},
            {
                preserveScroll: true,
                onError: (errors) =>
                    setActionError(
                        Object.values(errors)[0] ?? 'Request failed.',
                    ),
            },
        );
    };
    const allowedRetention = RETENTION_DAYS.filter(
        (days) =>
            backupRules?.maxRetentionDays == null ||
            days <= backupRules.maxRetentionDays,
    );
    const defaultRetention = String(
        Math.max(...allowedRetention.filter((days) => days <= 14), 7),
    );
    const [tab, setTab] = useState<Tab>('snapshots');
    const [driver, setDriver] = useState<string>('s3');

    const defaultServer = servers[0];
    const snapForm = useForm({
        server_ulid: defaultServer?.ulid ?? '',
        name: defaultServer
            ? `${defaultServer.name}-os-${new Date().toISOString().slice(0, 10)}`
            : '',
    });
    const snapErrors = snapForm.errors as Record<string, string | undefined>;
    const selectedSnapServer = servers.find(
        (s) => s.ulid === snapForm.data.server_ulid,
    );

    const submitSnapshot = (e: FormEvent) => {
        e.preventDefault();
        snapForm.post('/backups/snapshots', {
            preserveScroll: true,
        });
    };

    const tabs: { key: Tab; label: string; count?: number }[] = [
        {
            key: 'snapshots',
            label: 'OS Snapshots & Provider Backups',
            count: snapshots.length,
        },
        {
            key: 'schedules',
            label: 'Automated S3 / R2 Schedules',
            count: schedules.length,
        },
        {
            key: 'destinations',
            label: 'Storage Destinations',
            count: destinations.length,
        },
    ];

    return (
        <>
            <Head title="Backups & Snapshots" />
            <div className="mx-auto flex w-full max-w-[1440px] flex-1 flex-col gap-6 p-6 lg:p-8">
                <div>
                    <h1 className="text-3xl font-bold tracking-tight">
                        Backups &amp; Snapshots
                    </h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        Create full server OS snapshots on DigitalOcean,
                        Hetzner, or custom servers, or schedule automated
                        backups to S3, Cloudflare R2, Backblaze B2, Wasabi, and
                        custom S3-compatible storage.
                    </p>
                </div>

                {/* DIGITALOCEAN UNDERLINE TABS */}
                <div
                    role="tablist"
                    aria-label="Backup sections"
                    className="flex gap-1 overflow-x-auto border-b"
                >
                    {tabs.map((t) => (
                        <button
                            key={t.key}
                            type="button"
                            role="tab"
                            aria-selected={tab === t.key}
                            onClick={() => setTab(t.key)}
                            className={cn(
                                '-mb-px inline-flex items-center gap-2 border-b-2 px-4 py-2.5 text-sm whitespace-nowrap transition-colors',
                                tab === t.key
                                    ? 'border-primary font-semibold text-primary'
                                    : 'border-transparent text-muted-foreground hover:text-foreground',
                            )}
                        >
                            <span>{t.label}</span>
                            {t.count !== undefined && t.count > 0 ? (
                                <span className="rounded-full bg-muted px-2 py-0.5 text-xs font-medium text-muted-foreground">
                                    {t.count}
                                </span>
                            ) : null}
                        </button>
                    ))}
                </div>

                {/* TAB 1: PROVIDER OS SNAPSHOTS & CUSTOM SERVER BACKUPS */}
                {tab === 'snapshots' ? (
                    <div className="flex flex-col gap-6">
                        <section className="rounded-xl border bg-card p-6 shadow-2xs">
                            <div className="flex flex-wrap items-start justify-between gap-4">
                                <div>
                                    <h2 className="flex items-center gap-2 text-base font-semibold">
                                        <Camera className="size-4 text-primary" />
                                        Take Full Server OS Snapshot / Backup
                                    </h2>
                                    <p className="mt-1 text-xs text-muted-foreground">
                                        {selectedSnapServer?.mode === 'byo'
                                            ? 'Custom server selected: creates a compressed OS config & application archive in /var/backups/upentra over SSH.'
                                            : selectedSnapServer
                                              ? `Provider snapshot via ${selectedSnapServer.provider ?? 'cloud provider'} API: creates a full disk OS copy of ${selectedSnapServer.name}.`
                                              : 'Select a ready server to capture a full OS copy or backup.'}
                                    </p>
                                </div>
                                <div className="flex items-center gap-2 text-xs text-muted-foreground">
                                    <span className="rounded-md border bg-muted/40 px-2 py-0.5 font-medium">
                                        DigitalOcean
                                    </span>
                                    <span className="rounded-md border bg-muted/40 px-2 py-0.5 font-medium">
                                        Hetzner
                                    </span>
                                    <span className="rounded-md border bg-muted/40 px-2 py-0.5 font-medium">
                                        Custom SSH
                                    </span>
                                </div>
                            </div>

                            {servers.length === 0 ? (
                                <div className="mt-4 rounded-lg border border-dashed p-5 text-sm text-muted-foreground">
                                    No ready servers available.{' '}
                                    <Link
                                        href="/servers/create"
                                        className="font-medium text-primary hover:underline"
                                    >
                                        Add a server →
                                    </Link>
                                </div>
                            ) : (
                                <form
                                    onSubmit={submitSnapshot}
                                    className="mt-5 grid gap-4 sm:grid-cols-[1.2fr_1.5fr_auto]"
                                >
                                    <div className="space-y-1.5">
                                        <Label htmlFor="snap-server">
                                            Server
                                        </Label>
                                        <select
                                            id="snap-server"
                                            value={snapForm.data.server_ulid}
                                            onChange={(e) => {
                                                const ulid = e.target.value;
                                                const srv = servers.find(
                                                    (s) => s.ulid === ulid,
                                                );
                                                snapForm.setData({
                                                    server_ulid: ulid,
                                                    name: srv
                                                        ? `${srv.name}-os-${new Date().toISOString().slice(0, 10)}`
                                                        : '',
                                                });
                                            }}
                                            className="flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                        >
                                            {servers.map((s) => (
                                                <option
                                                    key={s.ulid}
                                                    value={s.ulid}
                                                >
                                                    {s.name} (
                                                    {s.provider ?? 'Custom'})
                                                </option>
                                            ))}
                                        </select>
                                        <InputError
                                            message={snapErrors.server_ulid}
                                        />
                                    </div>

                                    <div className="space-y-1.5">
                                        <Label htmlFor="snap-name">
                                            Snapshot / OS Backup Name
                                        </Label>
                                        <Input
                                            id="snap-name"
                                            value={snapForm.data.name}
                                            onChange={(e) =>
                                                snapForm.setData(
                                                    'name',
                                                    e.target.value,
                                                )
                                            }
                                            placeholder="uprenta-os-2026-11-26"
                                            className="font-mono text-sm"
                                            required
                                        />
                                        <InputError message={snapErrors.name} />
                                    </div>

                                    <div className="flex items-end">
                                        <Button
                                            type="submit"
                                            className="rounded-full px-5"
                                            disabled={
                                                snapForm.processing ||
                                                !snapForm.data.server_ulid
                                            }
                                        >
                                            <Camera className="mr-1.5 size-4" />
                                            {snapForm.processing
                                                ? 'Creating…'
                                                : 'Take OS Snapshot'}
                                        </Button>
                                    </div>
                                </form>
                            )}
                        </section>

                        {snapshots.length === 0 ? (
                            <EmptyState
                                title="No server OS snapshots yet"
                                description="Take an on-demand OS snapshot above to capture a full copy of your DigitalOcean droplet, Hetzner server, or custom Ubuntu server."
                            />
                        ) : (
                            <div className="overflow-x-auto rounded-xl border bg-card shadow-2xs">
                                <table className="w-full text-left text-sm">
                                    <thead className="border-b bg-muted/30 text-xs text-muted-foreground">
                                        <tr>
                                            <th className="px-4 py-3 font-medium">
                                                Snapshot Name
                                            </th>
                                            <th className="px-4 py-3 font-medium">
                                                Server
                                            </th>
                                            <th className="px-4 py-3 font-medium">
                                                Provider / Type
                                            </th>
                                            <th className="px-4 py-3 font-medium">
                                                Status
                                            </th>
                                            <th className="px-4 py-3 font-medium">
                                                Created
                                            </th>
                                            <th className="px-4 py-3 text-right font-medium">
                                                Actions
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y">
                                        {snapshots.map((sn) => (
                                            <tr key={sn.ulid}>
                                                <td className="px-4 py-3 font-mono font-medium">
                                                    {sn.name}
                                                </td>
                                                <td className="px-4 py-3">
                                                    <Link
                                                        href={`/servers/${sn.serverUlid}?tab=backups`}
                                                        className="inline-flex items-center gap-1.5 font-medium text-primary hover:underline"
                                                    >
                                                        <ServerIcon className="size-3.5" />
                                                        {sn.serverName}
                                                    </Link>
                                                </td>
                                                <td className="px-4 py-3">
                                                    <span className="rounded-md border bg-muted/40 px-2 py-0.5 text-xs font-medium">
                                                        {sn.provider}
                                                    </span>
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
                                                <td className="px-4 py-3 text-xs text-muted-foreground">
                                                    {new Date(
                                                        sn.createdAt,
                                                    ).toLocaleString()}
                                                </td>
                                                <td className="flex items-center justify-end gap-1 px-4 py-3">
                                                    {sn.canRestore ? (
                                                        <RestoreSnapshotDialog
                                                            snapshot={sn}
                                                            wholeDisk={
                                                                sn.replacesDisk
                                                            }
                                                        />
                                                    ) : null}
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="sm"
                                                        aria-label={`Remove snapshot ${sn.name}`}
                                                        onClick={() => {
                                                            if (
                                                                confirm(
                                                                    `Remove snapshot record "${sn.name}"?`,
                                                                )
                                                            ) {
                                                                router.delete(
                                                                    `/backups/snapshots/${sn.ulid}`,
                                                                    {
                                                                        preserveScroll: true,
                                                                    },
                                                                );
                                                            }
                                                        }}
                                                    >
                                                        <Trash2 className="size-4 text-destructive" />
                                                    </Button>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </div>
                ) : null}

                {/* TAB 2: AUTOMATED S3 / R2 / B2 SCHEDULES */}
                {tab === 'schedules' ? (
                    <div className="flex flex-col gap-6">
                        <section className="rounded-xl border bg-card p-6 shadow-2xs">
                            <h2 className="flex items-center gap-2 text-base font-semibold">
                                <Database className="size-4 text-primary" />
                                Automated Backup Schedules
                            </h2>
                            <p className="mt-1 text-xs text-muted-foreground">
                                Schedule recurring backups of full servers or
                                specific databases to your object storage
                                destinations.
                            </p>

                            {destinations.length === 0 ||
                            servers.length === 0 ? (
                                <div className="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-dashed p-5">
                                    <div className="text-sm">
                                        <p className="font-medium">
                                            Add a storage destination first
                                        </p>
                                        <p className="text-xs text-muted-foreground">
                                            Connect Amazon S3, Cloudflare R2,
                                            Backblaze B2, or a custom endpoint
                                            to schedule automated backups.
                                        </p>
                                    </div>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        onClick={() => setTab('destinations')}
                                    >
                                        Configure Storage Destination →
                                    </Button>
                                </div>
                            ) : (
                                <Form
                                    action="/backups/schedules"
                                    method="post"
                                    className="mt-5 grid gap-3 sm:grid-cols-5"
                                >
                                    {({ processing, errors }) => (
                                        <>
                                            <PlanLimitAlert
                                                className="sm:col-span-5"
                                                quota={backupRules?.quota}
                                                message={
                                                    errors.plan ??
                                                    errors.retention_days ??
                                                    errors.frequency ??
                                                    errors.database_ulid
                                                }
                                            />
                                            <select
                                                name="destination_ulid"
                                                aria-label="Destination"
                                                className="flex h-9 rounded-md border border-input bg-background px-3 text-sm"
                                                required
                                            >
                                                {destinations.map((d) => (
                                                    <option
                                                        key={d.ulid}
                                                        value={d.ulid}
                                                    >
                                                        {d.name}
                                                    </option>
                                                ))}
                                            </select>
                                            <select
                                                name="server_ulid"
                                                aria-label="Server"
                                                className="flex h-9 rounded-md border border-input bg-background px-3 text-sm"
                                                required
                                                value={scheduleServer}
                                                onChange={(e) =>
                                                    setScheduleServer(
                                                        e.target.value,
                                                    )
                                                }
                                            >
                                                {servers.map((s) => (
                                                    <option
                                                        key={s.ulid}
                                                        value={s.ulid}
                                                    >
                                                        {s.name}
                                                    </option>
                                                ))}
                                            </select>
                                            <select
                                                name="database_ulid"
                                                aria-label="Database"
                                                className="flex h-9 rounded-md border border-input bg-background px-3 text-sm"
                                            >
                                                <option value="">
                                                    Server files (nginx,
                                                    supervisor, apps)
                                                </option>
                                                {databases
                                                    .filter(
                                                        (db) =>
                                                            db.serverUlid ===
                                                                undefined ||
                                                            db.serverUlid ===
                                                                scheduleServer,
                                                    )
                                                    .map((db) => (
                                                        <option
                                                            key={db.ulid}
                                                            value={db.ulid}
                                                        >
                                                            {db.name}
                                                        </option>
                                                    ))}
                                            </select>
                                            <select
                                                name="frequency"
                                                aria-label="Frequency"
                                                className="flex h-9 rounded-md border border-input bg-background px-3 text-sm"
                                                defaultValue="daily"
                                            >
                                                <option
                                                    value="hourly"
                                                    disabled={
                                                        backupRules?.hourly ===
                                                        false
                                                    }
                                                    title={
                                                        backupRules?.hourlyMessage ??
                                                        undefined
                                                    }
                                                >
                                                    Hourly
                                                    {backupRules?.hourly ===
                                                    false
                                                        ? ' (upgrade)'
                                                        : ''}
                                                </option>
                                                <option value="daily">
                                                    Daily
                                                </option>
                                                <option value="weekly">
                                                    Weekly
                                                </option>
                                            </select>
                                            <div className="flex gap-2">
                                                <select
                                                    name="retention_days"
                                                    aria-label="Retention"
                                                    className="flex h-9 flex-1 rounded-md border border-input bg-background px-2 text-sm"
                                                    defaultValue={
                                                        defaultRetention
                                                    }
                                                >
                                                    {RETENTION_DAYS.map(
                                                        (days) => (
                                                            <option
                                                                key={days}
                                                                value={days}
                                                                disabled={
                                                                    !allowedRetention.includes(
                                                                        days,
                                                                    )
                                                                }
                                                            >
                                                                {days}d
                                                                {allowedRetention.includes(
                                                                    days,
                                                                )
                                                                    ? ''
                                                                    : ' (upgrade)'}
                                                            </option>
                                                        ),
                                                    )}
                                                </select>
                                                <input
                                                    type="hidden"
                                                    name="encrypt"
                                                    value={encrypt ? '1' : '0'}
                                                />
                                                <label
                                                    className="flex items-center gap-1.5 text-xs whitespace-nowrap text-muted-foreground"
                                                    title="AES-256 with a key kept by Upentra for this destination"
                                                >
                                                    <input
                                                        type="checkbox"
                                                        checked={encrypt}
                                                        onChange={(e) =>
                                                            setEncrypt(
                                                                e.target
                                                                    .checked,
                                                            )
                                                        }
                                                    />
                                                    Encrypt
                                                </label>
                                                <Button
                                                    type="submit"
                                                    disabled={
                                                        processing ||
                                                        backupRules?.quota
                                                            .reached === true
                                                    }
                                                >
                                                    Schedule
                                                </Button>
                                            </div>
                                        </>
                                    )}
                                </Form>
                            )}
                        </section>

                        {schedules.length > 0 ? (
                            <div className="divide-y rounded-xl border bg-card shadow-2xs">
                                {schedules.map((s) => (
                                    <div
                                        key={s.ulid}
                                        className="flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-sm"
                                    >
                                        <div>
                                            <span className="font-semibold">
                                                {s.serverName}
                                            </span>
                                            {s.databaseName ? (
                                                <span className="ml-1.5 font-mono text-xs text-muted-foreground">
                                                    / {s.databaseName}
                                                </span>
                                            ) : null}
                                            <span className="ml-3 text-xs text-muted-foreground">
                                                {s.kind === 'files'
                                                    ? 'server files · '
                                                    : ''}
                                                {s.frequency} ·{' '}
                                                {s.retentionDays}d retention →{' '}
                                                {s.destinationName}
                                                {s.encrypt
                                                    ? ' · encrypted'
                                                    : ''}
                                            </span>
                                        </div>
                                        <div className="flex items-center gap-1">
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                onClick={() =>
                                                    postAction(
                                                        `/backups/schedules/${s.ulid}/run`,
                                                    )
                                                }
                                            >
                                                <Play className="mr-1 size-3.5" />
                                                Run now
                                            </Button>
                                            <Button
                                                variant="ghost"
                                                size="sm"
                                                onClick={() =>
                                                    router.delete(
                                                        `/backups/schedules/${s.ulid}`,
                                                    )
                                                }
                                            >
                                                <Trash2 className="size-4 text-destructive" />
                                            </Button>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        ) : null}

                        {backups.length > 0 ? (
                            <section className="space-y-3">
                                <h3 className="text-base font-semibold">
                                    Recent Archive Backups
                                </h3>
                                <p className="text-xs text-muted-foreground">
                                    A backup is marked completed only after
                                    Upentra checks the uploaded copy in your
                                    bucket (size and MD5).
                                </p>
                                {actionError ? (
                                    <p
                                        role="alert"
                                        className="text-sm text-destructive"
                                    >
                                        {actionError}
                                    </p>
                                ) : null}
                                <div className="overflow-x-auto rounded-xl border bg-card shadow-2xs">
                                    <table className="w-full text-sm">
                                        <thead className="border-b bg-muted/30 text-left text-xs text-muted-foreground">
                                            <tr>
                                                <th className="px-4 py-2.5 font-medium">
                                                    Status
                                                </th>
                                                <th className="px-4 py-2.5 font-medium">
                                                    Target
                                                </th>
                                                <th className="px-4 py-2.5 font-medium">
                                                    Destination
                                                </th>
                                                <th className="px-4 py-2.5 font-medium">
                                                    Archive
                                                </th>
                                                <th className="px-4 py-2.5 font-medium">
                                                    Created
                                                </th>
                                                <th className="px-4 py-2.5 text-right font-medium">
                                                    Action
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y">
                                            {backups.map((b) => (
                                                <tr key={b.ulid}>
                                                    <td className="max-w-[260px] px-4 py-2.5 align-top">
                                                        <StatusDot
                                                            status={backupDot(
                                                                b.status,
                                                            )}
                                                            label={
                                                                b.status ===
                                                                    'completed' &&
                                                                b.verifiedAt
                                                                    ? 'verified'
                                                                    : b.status
                                                            }
                                                        />
                                                        {b.failureReason ? (
                                                            <p className="mt-1 text-xs text-destructive">
                                                                {
                                                                    b.failureReason
                                                                }
                                                            </p>
                                                        ) : null}
                                                        {b.restoreStatus ? (
                                                            <p
                                                                className={`mt-1 text-xs ${b.restoreStatus === 'failed' ? 'text-destructive' : 'text-muted-foreground'}`}
                                                            >
                                                                Restore{' '}
                                                                {
                                                                    b.restoreStatus
                                                                }
                                                                {b.restoreMessage
                                                                    ? `: ${b.restoreMessage}`
                                                                    : ''}
                                                            </p>
                                                        ) : null}
                                                    </td>
                                                    <td className="px-4 py-2.5">
                                                        {b.serverName}
                                                        {b.databaseName
                                                            ? ` / ${b.databaseName}`
                                                            : ''}
                                                    </td>
                                                    <td className="px-4 py-2.5 text-muted-foreground">
                                                        {b.destinationName}
                                                    </td>
                                                    <td className="px-4 py-2.5 align-top text-xs text-muted-foreground">
                                                        <div className="font-mono break-all">
                                                            {b.storagePath ??
                                                                '—'}
                                                        </div>
                                                        <div className="mt-0.5">
                                                            {formatBytes(
                                                                b.sizeBytes,
                                                            )}
                                                            {b.encrypted
                                                                ? ' · encrypted'
                                                                : ''}
                                                            {b.checksum
                                                                ? ` · sha256 ${b.checksum.slice(0, 12)}…`
                                                                : ''}
                                                        </div>
                                                    </td>
                                                    <td className="px-4 py-2.5 text-xs text-muted-foreground">
                                                        {new Date(
                                                            b.createdAt,
                                                        ).toLocaleString()}
                                                    </td>
                                                    <td className="px-4 py-2.5 text-right">
                                                        {b.canRestore ? (
                                                            <Button
                                                                variant="outline"
                                                                size="sm"
                                                                onClick={() => {
                                                                    if (
                                                                        confirm(
                                                                            b.kind ===
                                                                                'files'
                                                                                ? `Unpack this backup into /var/backups/upentra/restores on ${b.serverName}? Live files are not changed.`
                                                                                : `Restore ${b.databaseName} on ${b.serverName}? This replaces the current data in that database.`,
                                                                        )
                                                                    ) {
                                                                        postAction(
                                                                            `/backups/${b.ulid}/restore`,
                                                                        );
                                                                    }
                                                                }}
                                                            >
                                                                <RotateCcw className="mr-1.5 size-3.5" />
                                                                Restore
                                                            </Button>
                                                        ) : (
                                                            '—'
                                                        )}
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </section>
                        ) : null}
                    </div>
                ) : null}

                {/* TAB 3: STORAGE DESTINATIONS */}
                {tab === 'destinations' ? (
                    <div className="flex flex-col gap-6">
                        <section className="rounded-xl border bg-card p-6 shadow-2xs">
                            <h2 className="flex items-center gap-2 text-base font-semibold">
                                <Cloud className="size-4 text-primary" />
                                Add Storage Destination
                            </h2>
                            <p className="mt-1 text-xs text-muted-foreground">
                                Connect Amazon S3, Cloudflare R2, Backblaze B2,
                                Wasabi, DigitalOcean Spaces, MinIO, or any
                                custom S3-compatible bucket.
                            </p>

                            <Form
                                action="/backups/destinations"
                                method="post"
                                className="mt-5 grid gap-4 sm:grid-cols-3"
                            >
                                {({ errors, processing }) => (
                                    <>
                                        <div className="space-y-1.5">
                                            <Label htmlFor="name">
                                                Destination Name
                                            </Label>
                                            <Input
                                                id="name"
                                                name="name"
                                                placeholder="Primary R2"
                                                required
                                            />
                                            <InputError message={errors.name} />
                                        </div>
                                        <div className="space-y-1.5">
                                            <Label htmlFor="driver">
                                                Provider / Driver
                                            </Label>
                                            <select
                                                id="driver"
                                                name="driver"
                                                value={driver}
                                                onChange={(e) =>
                                                    setDriver(e.target.value)
                                                }
                                                className="flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                            >
                                                <option value="s3">
                                                    Amazon S3
                                                </option>
                                                <option value="r2">
                                                    Cloudflare R2
                                                </option>
                                                <option value="b2">
                                                    Backblaze B2
                                                </option>
                                                <option value="wasabi">
                                                    Wasabi
                                                </option>
                                                <option value="custom">
                                                    Custom S3-Compatible (Spaces
                                                    / MinIO)
                                                </option>
                                            </select>
                                            <InputError
                                                message={errors.driver}
                                            />
                                        </div>
                                        <div className="space-y-1.5">
                                            <Label htmlFor="bucket">
                                                Bucket Name
                                            </Label>
                                            <Input
                                                id="bucket"
                                                name="bucket"
                                                placeholder="upentra-backups"
                                                required
                                            />
                                            <InputError
                                                message={errors.bucket}
                                            />
                                        </div>
                                        <div className="space-y-1.5">
                                            <Label htmlFor="region">
                                                Region (optional)
                                            </Label>
                                            <Input
                                                id="region"
                                                name="region"
                                                placeholder={
                                                    driver === 'wasabi'
                                                        ? 'us-east-1, eu-central-1, ap-northeast-1…'
                                                        : 'us-east-1 or auto'
                                                }
                                            />
                                            {driver === 'wasabi' ? (
                                                <p className="text-xs text-muted-foreground">
                                                    Defaults to us-east-1 when
                                                    left empty.
                                                </p>
                                            ) : null}
                                            <InputError
                                                message={errors.region}
                                            />
                                        </div>
                                        <div className="space-y-1.5 sm:col-span-2">
                                            <Label htmlFor="endpoint">
                                                Endpoint URL{' '}
                                                {driver === 'custom' ||
                                                driver === 'r2'
                                                    ? '(recommended)'
                                                    : '(optional)'}
                                            </Label>
                                            <Input
                                                id="endpoint"
                                                name="endpoint"
                                                type="url"
                                                placeholder={
                                                    driver === 'wasabi'
                                                        ? 'https://s3.<region>.wasabisys.com'
                                                        : 'https://nyc3.digitaloceanspaces.com'
                                                }
                                            />
                                            {driver === 'wasabi' ? (
                                                <p className="text-xs text-muted-foreground">
                                                    Leave empty to use the
                                                    endpoint for your region
                                                    (s3.wasabisys.com for
                                                    us-east-1).
                                                </p>
                                            ) : null}
                                            <InputError
                                                message={errors.endpoint}
                                            />
                                        </div>
                                        <div className="space-y-1.5">
                                            <Label htmlFor="access_key">
                                                Access Key ID
                                            </Label>
                                            <Input
                                                id="access_key"
                                                name="access_key"
                                                required
                                            />
                                            <InputError
                                                message={errors.access_key}
                                            />
                                        </div>
                                        <div className="space-y-1.5">
                                            <Label htmlFor="secret_key">
                                                Secret Access Key
                                            </Label>
                                            <Input
                                                id="secret_key"
                                                name="secret_key"
                                                type="password"
                                                required
                                            />
                                            <InputError
                                                message={errors.secret_key}
                                            />
                                        </div>
                                        <div className="flex items-end">
                                            <Button
                                                type="submit"
                                                className="rounded-full px-5"
                                                disabled={processing}
                                            >
                                                Add Destination
                                            </Button>
                                        </div>
                                    </>
                                )}
                            </Form>
                        </section>

                        {destinations.length > 0 ? (
                            <div className="divide-y rounded-xl border bg-card shadow-2xs">
                                {destinations.map((dest) => (
                                    <div
                                        key={dest.ulid}
                                        className="flex items-center justify-between px-4 py-3.5 text-sm"
                                    >
                                        <div className="flex items-center gap-3">
                                            <HardDrive className="size-4 text-primary" />
                                            <div>
                                                <div className="font-semibold">
                                                    {dest.name}
                                                </div>
                                                <div className="font-mono text-xs text-muted-foreground">
                                                    {dest.driver.toUpperCase()}{' '}
                                                    · {dest.bucket}
                                                    {dest.region
                                                        ? ` (${dest.region})`
                                                        : ''}
                                                    {dest.endpoint
                                                        ? ` · ${dest.endpoint}`
                                                        : ''}
                                                </div>
                                            </div>
                                        </div>
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            onClick={() =>
                                                router.delete(
                                                    `/backups/destinations/${dest.ulid}`,
                                                )
                                            }
                                        >
                                            <Trash2 className="size-4 text-destructive" />
                                        </Button>
                                    </div>
                                ))}
                            </div>
                        ) : null}
                    </div>
                ) : null}
            </div>
        </>
    );
}
