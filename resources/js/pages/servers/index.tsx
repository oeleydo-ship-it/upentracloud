import { Head, Link, router } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowUpDown,
    Camera,
    Check,
    Copy,
    FolderInput,
    HardDrive,
    MoreHorizontal,
    Plus,
    Power,
    RefreshCw,
    Scaling,
    Search,
    Server as ServerIcon,
    Star,
    Tag,
    Terminal,
    Trash2,
    Zap,
} from 'lucide-react';
import type { FormEvent } from 'react';
import { useEffect, useMemo, useState } from 'react';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { DestroyServerDialog } from '@/components/upentra/destroy-server-dialog';
import { ConnectFirstServer } from '@/components/upentra/connect-first-server';
import { useClipboard } from '@/hooks/use-clipboard';
import { useFavorites } from '@/hooks/use-favorites';
import type { ServerStatus, ServerSummary } from '@/types/servers';

type ProjectOption = {
    ulid: string;
    name: string;
};

type SortKey = 'name' | 'status' | 'cost' | 'apps';
type SortDir = 'asc' | 'desc';

const TRANSITIONAL_STATUSES: ServerStatus[] = [
    'pending',
    'creating',
    'waiting_for_ip',
    'connecting',
    'provisioning',
    'deleting',
];

function isBusyStatus(status: ServerStatus): boolean {
    return TRANSITIONAL_STATUSES.includes(status);
}

function isOffStatus(status: ServerStatus): boolean {
    return (
        status === 'offline' || status === 'suspended' || status === 'failed'
    );
}

function statusDotClass(server: ServerSummary): string {
    const status = server.status;
    if (status === 'ready' && server.sshUnreachable) {
        return 'bg-amber-500';
    }
    if (status === 'ready') {
        return 'bg-emerald-500';
    }
    if (status === 'deleting' || isBusyStatus(status)) {
        return 'bg-amber-500 animate-pulse';
    }
    if (status === 'failed') {
        return 'bg-destructive';
    }
    return 'bg-zinc-400';
}

function statusBadgeLabel(server: ServerSummary): string {
    if (server.status === 'ready' && server.sshUnreachable) {
        return 'SSH unreachable';
    }
    if (server.status === 'ready') {
        return 'Active';
    }
    if (server.status === 'offline') {
        return 'Off';
    }
    return server.statusLabel;
}

function formatUptime(provisionedAt?: string | null): string {
    if (!provisionedAt) {
        return '—';
    }
    const ms = Date.now() - new Date(provisionedAt).getTime();
    if (!Number.isFinite(ms) || ms < 0) {
        return '—';
    }
    const mins = Math.floor(ms / 60000);
    const days = Math.floor(mins / 1440);
    const hours = Math.floor((mins % 1440) / 60);
    const remMins = mins % 60;
    if (days > 0) {
        return `Up ${days}d ${hours}h`;
    }
    if (hours > 0) {
        return `Up ${hours}h ${remMins}m`;
    }
    return `Up ${Math.max(1, remMins)}m`;
}

function formatRelativeTime(iso?: string | null): string {
    if (!iso) {
        return 'Never';
    }
    const ms = Date.now() - new Date(iso).getTime();
    if (!Number.isFinite(ms) || ms < 0) {
        return 'Just now';
    }
    const hours = Math.floor(ms / 3600000);
    const days = Math.floor(hours / 24);
    if (days > 0) {
        return `${days}d ago`;
    }
    if (hours > 0) {
        return `${hours}h ago`;
    }
    const mins = Math.max(1, Math.floor(ms / 60000));
    return `${mins}m ago`;
}

function HealthBar({
    label,
    percent,
    detail,
}: {
    label: string;
    percent: number;
    detail: string;
}) {
    const clamped = Math.max(0, Math.min(100, Math.round(percent)));
    const barColor =
        clamped >= 85
            ? 'bg-rose-500'
            : clamped >= 70
              ? 'bg-amber-500'
              : 'bg-emerald-500';

    return (
        <div
            className="flex items-center gap-2 text-[11px]"
            title={`${label}: ${clamped}% (${detail})`}
        >
            <span className="w-7 shrink-0 font-medium text-muted-foreground">
                {label}
            </span>
            <div className="h-1.5 w-20 overflow-hidden rounded-full bg-muted dark:bg-slate-800">
                <div
                    className={`h-full rounded-full transition-all ${barColor}`}
                    style={{ width: `${clamped}%` }}
                />
            </div>
            <span className="w-8 text-right font-mono text-muted-foreground">
                {clamped}%
            </span>
        </div>
    );
}

export default function ServersIndex({
    servers: allServers,
    projects = [],
    can,
}: {
    servers: ServerSummary[];
    projects?: ProjectOption[];
    can: { create: boolean };
}) {
    const [query, setQuery] = useState('');
    const [statusFilter, setStatusFilter] = useState<string>('all');

    // A server being deleted stays in the list as "Deleting…" and drops out by itself
    // once the queue has destroyed it.
    const servers = allServers;

    // Creating, provisioning and deleting run in the queue: refresh the rows every few
    // seconds until they finish, so nobody has to reload the page to see the result.
    const busy = allServers.some((s) => isBusyStatus(s.status));
    useEffect(() => {
        if (!busy) {
            return;
        }
        const timer = window.setInterval(
            // reload() keeps scroll position and component state.
            () => router.reload({ only: ['servers'] }),
            3000,
        );
        return () => window.clearInterval(timer);
    }, [busy]);
    const [providerFilter, setProviderFilter] = useState<string>('all');
    const [regionFilter, setRegionFilter] = useState<string>('all');
    const [sortKey, setSortKey] = useState<SortKey>('name');
    const [sortDir, setSortDir] = useState<SortDir>('asc');
    const [selected, setSelected] = useState<string[]>([]);
    const [copied, copy] = useClipboard();
    const { isFavorite, toggleFavorite } = useFavorites();

    const [deleteTarget, setDeleteTarget] = useState<ServerSummary | null>(
        null,
    );
    const [bulkDeleteOpen, setBulkDeleteOpen] = useState(false);
    const [bulkDeleteTyped, setBulkDeleteTyped] = useState('');
    const [tagsTarget, setTagsTarget] = useState<ServerSummary | null>(null);
    const [tagsInput, setTagsInput] = useState('');
    const [moveTarget, setMoveTarget] = useState<ServerSummary | null>(null);
    const [moveProjectUlid, setMoveProjectUlid] = useState('');
    const [bulkTagOpen, setBulkTagOpen] = useState(false);
    const [bulkTagValue, setBulkTagValue] = useState('');

    const providers = useMemo(
        () =>
            Array.from(
                new Set(
                    servers
                        .map((s) => s.provider)
                        .filter((p): p is string => Boolean(p)),
                ),
            ).sort(),
        [servers],
    );

    const regions = useMemo(
        () =>
            Array.from(
                new Set(
                    servers
                        .map((s) => s.region?.toUpperCase())
                        .filter((r): r is string => Boolean(r)),
                ),
            ).sort(),
        [servers],
    );

    const filtered = useMemo(() => {
        const q = query.trim().toLowerCase();

        const rows = servers.filter((s) => {
            if (statusFilter === 'active' && s.status !== 'ready') {
                return false;
            }
            if (statusFilter === 'deleting' && s.status !== 'deleting') {
                return false;
            }
            if (statusFilter === 'off' && !isOffStatus(s.status)) {
                return false;
            }
            if (
                providerFilter !== 'all' &&
                (s.provider ?? '') !== providerFilter
            ) {
                return false;
            }
            if (
                regionFilter !== 'all' &&
                (s.region?.toUpperCase() ?? '') !== regionFilter
            ) {
                return false;
            }
            if (!q) {
                return true;
            }
            return (
                s.name.toLowerCase().includes(q) ||
                (s.ipv4 ?? '').toLowerCase().includes(q) ||
                (s.region ?? '').toLowerCase().includes(q) ||
                (s.provider ?? '').toLowerCase().includes(q) ||
                (s.tags ?? []).some((t) => t.toLowerCase().includes(q))
            );
        });

        const sorted = [...rows].sort((a, b) => {
            let cmp = 0;
            if (sortKey === 'name') {
                cmp = a.name.localeCompare(b.name);
            } else if (sortKey === 'status') {
                cmp = a.status.localeCompare(b.status);
            } else if (sortKey === 'cost') {
                cmp = Number(a.monthlyCost ?? 0) - Number(b.monthlyCost ?? 0);
            } else if (sortKey === 'apps') {
                cmp = (a.appsCount ?? 0) - (b.appsCount ?? 0);
            }
            return sortDir === 'asc' ? cmp : -cmp;
        });

        return sorted;
    }, [
        servers,
        query,
        statusFilter,
        providerFilter,
        regionFilter,
        sortKey,
        sortDir,
    ]);

    const readyCount = servers.filter((s) => s.status === 'ready').length;
    const totalMonthlySpend = filtered.reduce(
        (sum, s) => sum + Number(s.monthlyCost ?? 0),
        0,
    );

    const allFilteredSelected =
        filtered.length > 0 && filtered.every((s) => selected.includes(s.ulid));
    const someFilteredSelected =
        !allFilteredSelected && filtered.some((s) => selected.includes(s.ulid));
    const hasActiveFilters =
        query.trim() !== '' ||
        statusFilter !== 'all' ||
        providerFilter !== 'all' ||
        regionFilter !== 'all';

    const clearFilters = () => {
        setQuery('');
        setStatusFilter('all');
        setProviderFilter('all');
        setRegionFilter('all');
    };

    const toggleSort = (key: SortKey) => {
        if (sortKey === key) {
            setSortDir((d) => (d === 'asc' ? 'desc' : 'asc'));
        } else {
            setSortKey(key);
            setSortDir('asc');
        }
    };

    const toggleSelectAll = (checked: boolean) => {
        if (checked) {
            setSelected(filtered.map((s) => s.ulid));
        } else {
            setSelected([]);
        }
    };

    const toggleRow = (ulid: string, checked: boolean) => {
        setSelected((prev) =>
            checked
                ? [...new Set([...prev, ulid])]
                : prev.filter((id) => id !== ulid),
        );
    };

    const selectedServers = servers.filter((s) => selected.includes(s.ulid));
    const selectedWithApps = selectedServers.filter(
        (s) => (s.appsCount ?? 0) > 0,
    );
    const bulkDeletePhrase = `delete ${selectedServers.length} ${selectedServers.length === 1 ? 'server' : 'servers'}`;

    const postAction = (ulid: string, action: string) => {
        router.post(`/servers/${ulid}/${action}`, {}, { preserveScroll: true });
    };

    const runBulk = (
        action: 'reboot' | 'power-off' | 'tag' | 'delete',
        extra: Record<string, string> = {},
    ) => {
        router.post(
            '/servers/bulk',
            { action, servers: selected, ...extra },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setSelected([]);
                    setBulkTagOpen(false);
                    setBulkDeleteOpen(false);
                    setBulkDeleteTyped('');
                    setBulkTagValue('');
                },
            },
        );
    };

    const submitTags = (event: FormEvent) => {
        event.preventDefault();
        if (!tagsTarget) {
            return;
        }
        const tags = tagsInput
            .split(',')
            .map((t) => t.trim())
            .filter(Boolean);
        router.patch(
            `/servers/${tagsTarget.ulid}/tags`,
            { tags },
            {
                preserveScroll: true,
                onSuccess: () => setTagsTarget(null),
            },
        );
    };

    const submitMoveProject = (event: FormEvent) => {
        event.preventDefault();
        if (!moveTarget || !moveProjectUlid) {
            return;
        }
        router.post(
            `/servers/${moveTarget.ulid}/move-project`,
            { project: moveProjectUlid },
            {
                preserveScroll: true,
                onSuccess: () => setMoveTarget(null),
            },
        );
    };

    const renderOverflowMenu = (server: ServerSummary) => {
        const busy = isBusyStatus(server.status);
        const off = isOffStatus(server.status);
        const consoleDisabled = busy || off;

        return (
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        aria-label={`Actions for ${server.name}`}
                        className="h-8 w-8 p-0"
                    >
                        <MoreHorizontal className="size-4" />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end" className="w-56">
                    <DropdownMenuLabel className="text-[11px] font-medium text-muted-foreground">
                        State &amp; Access
                    </DropdownMenuLabel>
                    <DropdownMenuItem
                        disabled={consoleDisabled}
                        onSelect={() => {
                            if (!consoleDisabled) {
                                router.visit(
                                    `/servers/${server.ulid}?tab=console`,
                                );
                            }
                        }}
                        title={
                            consoleDisabled
                                ? `Console unavailable while server is ${server.statusLabel}`
                                : 'Open SSH / Web Console'
                        }
                    >
                        <Terminal className="mr-2 size-4" />
                        Open Console / SSH
                    </DropdownMenuItem>
                    <DropdownMenuItem
                        disabled={server.status !== 'ready'}
                        onSelect={() => postAction(server.ulid, 'reboot')}
                        title={
                            server.status !== 'ready'
                                ? `Cannot restart while ${server.statusLabel}`
                                : 'Gracefully reboot server'
                        }
                    >
                        <RefreshCw className="mr-2 size-4" />
                        Restart Server
                    </DropdownMenuItem>
                    {server.mode !== 'byo' ? (
                        server.status === 'offline' ? (
                            <DropdownMenuItem
                                disabled={busy}
                                onSelect={() =>
                                    postAction(server.ulid, 'power-on')
                                }
                            >
                                <Power className="mr-2 size-4 text-emerald-600" />
                                Turn On
                            </DropdownMenuItem>
                        ) : (
                            <DropdownMenuItem
                                disabled={server.status !== 'ready'}
                                onSelect={() =>
                                    postAction(server.ulid, 'power-off')
                                }
                            >
                                <Power className="mr-2 size-4" />
                                Power Off
                            </DropdownMenuItem>
                        )
                    ) : null}

                    <DropdownMenuSeparator />
                    <DropdownMenuLabel className="text-[11px] font-medium text-muted-foreground">
                        Backups &amp; Scaling
                    </DropdownMenuLabel>
                    <DropdownMenuItem
                        disabled={
                            server.status !== 'ready' || server.mode === 'byo'
                        }
                        onSelect={() =>
                            router.post(
                                `/servers/${server.ulid}/snapshots`,
                                {},
                                { preserveScroll: true },
                            )
                        }
                        title={
                            server.status !== 'ready'
                                ? `Snapshots unavailable while ${server.statusLabel}`
                                : 'Take on-demand provider snapshot'
                        }
                    >
                        <Camera className="mr-2 size-4" />
                        Take Snapshot
                    </DropdownMenuItem>
                    <DropdownMenuItem onSelect={() => router.visit('/backups')}>
                        <HardDrive className="mr-2 size-4" />
                        Manage Backups
                    </DropdownMenuItem>
                    <DropdownMenuItem
                        disabled={busy}
                        onSelect={() =>
                            router.visit(`/servers/${server.ulid}?tab=settings`)
                        }
                    >
                        <Scaling className="mr-2 size-4" />
                        Resize Plan
                    </DropdownMenuItem>

                    <DropdownMenuSeparator />
                    <DropdownMenuLabel className="text-[11px] font-medium text-muted-foreground">
                        Organization
                    </DropdownMenuLabel>
                    <DropdownMenuItem
                        onSelect={() => {
                            setTagsTarget(server);
                            setTagsInput((server.tags ?? []).join(', '));
                        }}
                    >
                        <Tag className="mr-2 size-4" />
                        Edit Tags
                    </DropdownMenuItem>
                    {projects.length > 1 ? (
                        <DropdownMenuItem
                            onSelect={() => {
                                setMoveTarget(server);
                                setMoveProjectUlid(projects[0]?.ulid ?? '');
                            }}
                        >
                            <FolderInput className="mr-2 size-4" />
                            Move to Project
                        </DropdownMenuItem>
                    ) : null}
                    <DropdownMenuItem onSelect={() => copy(server.ulid)}>
                        <Copy className="mr-2 size-4" />
                        Copy Server ID
                    </DropdownMenuItem>

                    <DropdownMenuSeparator />
                    {server.mode !== 'byo' && server.status !== 'offline' ? (
                        <DropdownMenuItem
                            disabled={server.status === 'deleting'}
                            onSelect={() =>
                                postAction(server.ulid, 'power-off')
                            }
                            className="text-rose-600 focus:bg-rose-950/15 focus:text-rose-600 dark:text-rose-400 dark:focus:bg-rose-950/50 dark:focus:text-rose-400"
                        >
                            <Zap className="mr-2 size-4" />
                            Force Power Off
                        </DropdownMenuItem>
                    ) : null}
                    <DropdownMenuItem
                        disabled={server.status === 'deleting'}
                        onSelect={() => setDeleteTarget(server)}
                        className="text-rose-600 focus:bg-rose-950/15 focus:text-rose-600 dark:text-rose-400 dark:focus:bg-rose-950/50 dark:focus:text-rose-400"
                    >
                        <Trash2 className="mr-2 size-4" />
                        Delete Server
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>
        );
    };

    const renderHealthCell = (server: ServerSummary) => {
        if (isBusyStatus(server.status) || server.status === 'failed') {
            return (
                <div className="flex max-w-[200px] flex-col gap-1">
                    <div className="h-1.5 w-full overflow-hidden rounded-full bg-amber-500/20">
                        <div className="h-full w-2/3 animate-pulse rounded-full bg-amber-500" />
                    </div>
                    <span className="truncate text-[11px] text-amber-700 dark:text-amber-400">
                        {server.statusStepText ?? server.statusLabel}
                    </span>
                </div>
            );
        }

        if (isOffStatus(server.status)) {
            return (
                <span className="text-xs text-muted-foreground">
                    Offline — no live metrics
                </span>
            );
        }

        const m = server.latestMetric;
        if (!m) {
            return (
                <span className="text-xs text-muted-foreground">
                    Waiting for agent…
                </span>
            );
        }

        const memPct =
            m.memoryTotalMb > 0 ? (m.memoryUsedMb / m.memoryTotalMb) * 100 : 0;
        const diskPct =
            m.diskTotalGb > 0 ? (m.diskUsedGb / m.diskTotalGb) * 100 : 0;

        return (
            <div className="flex flex-col gap-1">
                <HealthBar
                    label="CPU"
                    percent={m.cpuPercent}
                    detail={`Load ${m.load1.toFixed(2)}`}
                />
                <HealthBar
                    label="RAM"
                    percent={memPct}
                    detail={`${m.memoryUsedMb}/${m.memoryTotalMb} MB`}
                />
                <HealthBar
                    label="Disk"
                    percent={diskPct}
                    detail={`${m.diskUsedGb.toFixed(1)}/${m.diskTotalGb.toFixed(1)} GB`}
                />
            </div>
        );
    };

    return (
        <>
            <Head title="Servers" />
            <div className="mx-auto flex w-full max-w-[1440px] flex-1 flex-col gap-6 p-6 lg:p-8">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <div className="flex flex-wrap items-center gap-2.5">
                            <h1 className="text-3xl font-bold tracking-tight">
                                Servers
                            </h1>
                            {servers.length > 0 ? (
                                <>
                                    <span className="rounded-full bg-muted px-2.5 py-0.5 text-xs font-medium text-muted-foreground">
                                        {readyCount}/{servers.length} active
                                    </span>
                                    <span className="rounded-full border bg-card px-2.5 py-0.5 font-mono text-xs font-medium text-foreground">
                                        ${totalMonthlySpend.toFixed(2)}/mo total
                                    </span>
                                </>
                            ) : null}
                        </div>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Cloud droplets, virtual machines, and connected
                            Ubuntu 24.04 servers.
                        </p>
                    </div>
                    {can.create && servers.length > 0 ? (
                        <Button asChild className="rounded-full px-5">
                            <Link href="/servers/create">
                                <Plus className="mr-1.5 size-4" />
                                Add server
                            </Link>
                        </Button>
                    ) : null}
                </div>

                {servers.length === 0 ? (
                    <ConnectFirstServer canCreate={can.create} />
                ) : (
                    <>
                        {/* FILTER BAR */}
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <div className="relative min-w-[240px] flex-1 sm:max-w-sm">
                                <Search className="pointer-events-none absolute top-2.5 left-3 size-4 text-muted-foreground" />
                                <Input
                                    value={query}
                                    onChange={(e) => setQuery(e.target.value)}
                                    placeholder="Filter by name, IP, or region…"
                                    className="bg-card pl-9 text-sm"
                                />
                            </div>

                            <div className="flex flex-wrap items-center gap-2">
                                <div className="inline-flex rounded-lg border bg-card p-0.5 text-xs">
                                    {(
                                        [
                                            ['all', 'All'],
                                            ['active', 'Active'],
                                            ['deleting', 'Deleting'],
                                            ['off', 'Off'],
                                        ] as const
                                    ).map(([key, label]) => (
                                        <button
                                            key={key}
                                            type="button"
                                            onClick={() => setStatusFilter(key)}
                                            className={`rounded-md px-2.5 py-1 font-medium transition-colors ${
                                                statusFilter === key
                                                    ? 'bg-primary text-primary-foreground'
                                                    : 'text-muted-foreground hover:text-foreground'
                                            }`}
                                        >
                                            {label}
                                        </button>
                                    ))}
                                </div>

                                {providers.length > 0 ? (
                                    <select
                                        aria-label="Filter by provider"
                                        value={providerFilter}
                                        onChange={(e) =>
                                            setProviderFilter(e.target.value)
                                        }
                                        className="h-8 rounded-lg border bg-card px-2.5 text-xs text-foreground"
                                    >
                                        <option value="all">
                                            All providers
                                        </option>
                                        {providers.map((p) => (
                                            <option key={p} value={p}>
                                                {p}
                                            </option>
                                        ))}
                                    </select>
                                ) : null}

                                {regions.length > 0 ? (
                                    <select
                                        aria-label="Filter by region"
                                        value={regionFilter}
                                        onChange={(e) =>
                                            setRegionFilter(e.target.value)
                                        }
                                        className="h-8 rounded-lg border bg-card px-2.5 text-xs text-foreground"
                                    >
                                        <option value="all">All regions</option>
                                        {regions.map((r) => (
                                            <option key={r} value={r}>
                                                {r}
                                            </option>
                                        ))}
                                    </select>
                                ) : null}

                                {hasActiveFilters ? (
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="ghost"
                                        onClick={clearFilters}
                                        className="h-8 px-2.5 text-xs text-muted-foreground hover:text-foreground"
                                    >
                                        Clear filters
                                    </Button>
                                ) : null}
                            </div>
                        </div>

                        {/* DESKTOP 6-COLUMN TABLE */}
                        <div className="hidden overflow-x-auto rounded-xl border bg-card shadow-2xs md:block">
                            <table className="w-full text-left text-sm">
                                <thead className="border-b bg-muted/30 text-xs text-muted-foreground">
                                    <tr>
                                        <th className="px-4 py-3 font-medium">
                                            <div className="flex items-center gap-3">
                                                <Checkbox
                                                    checked={
                                                        allFilteredSelected
                                                            ? true
                                                            : someFilteredSelected
                                                              ? 'indeterminate'
                                                              : false
                                                    }
                                                    onCheckedChange={(v) =>
                                                        toggleSelectAll(
                                                            Boolean(v),
                                                        )
                                                    }
                                                    aria-label="Select all servers"
                                                />
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        toggleSort('name')
                                                    }
                                                    className="inline-flex items-center gap-1 font-medium hover:text-foreground"
                                                >
                                                    Server &amp; Specs
                                                    <ArrowUpDown className="size-3" />
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        toggleSort('status')
                                                    }
                                                    className="inline-flex items-center gap-1 text-[11px] font-normal hover:text-foreground"
                                                >
                                                    Status
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        toggleSort('cost')
                                                    }
                                                    className="inline-flex items-center gap-1 text-[11px] font-normal hover:text-foreground"
                                                >
                                                    Cost
                                                </button>
                                            </div>
                                        </th>
                                        <th className="px-4 py-3 font-medium">
                                            IP Address
                                        </th>
                                        <th className="px-4 py-3 font-medium">
                                            Live Health
                                        </th>
                                        <th className="px-4 py-3 font-medium">
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    toggleSort('apps')
                                                }
                                                className="inline-flex items-center gap-1 font-medium hover:text-foreground"
                                            >
                                                Apps
                                                <ArrowUpDown className="size-3" />
                                            </button>
                                        </th>
                                        <th className="px-4 py-3 font-medium">
                                            Uptime &amp; Backup
                                        </th>
                                        <th className="px-4 py-3 text-right font-medium">
                                            Actions
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {filtered.length === 0 ? (
                                        <tr>
                                            <td
                                                colSpan={6}
                                                className="px-4 py-8 text-center text-sm text-muted-foreground"
                                            >
                                                No servers match your filters.
                                            </td>
                                        </tr>
                                    ) : (
                                        filtered.map((server) => {
                                            const favId = `server:${server.ulid}`;
                                            const starred = isFavorite(favId);
                                            const isSelected =
                                                selected.includes(server.ulid);
                                            const busy = isBusyStatus(
                                                server.status,
                                            );
                                            const off = isOffStatus(
                                                server.status,
                                            );
                                            const consoleDisabled = busy || off;

                                            return (
                                                <tr
                                                    key={server.ulid}
                                                    className="transition-colors hover:bg-muted/20"
                                                >
                                                    {/* 1. SERVER & SPECS */}
                                                    <td className="px-4 py-3.5">
                                                        <div className="flex items-start gap-2.5">
                                                            <Checkbox
                                                                className="mt-1"
                                                                checked={
                                                                    isSelected
                                                                }
                                                                onCheckedChange={(
                                                                    v,
                                                                ) =>
                                                                    toggleRow(
                                                                        server.ulid,
                                                                        Boolean(
                                                                            v,
                                                                        ),
                                                                    )
                                                                }
                                                                aria-label={`Select ${server.name}`}
                                                            />
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    toggleFavorite(
                                                                        {
                                                                            id: favId,
                                                                            title: server.name,
                                                                            href: `/servers/${server.ulid}`,
                                                                            kind: 'server',
                                                                        },
                                                                    )
                                                                }
                                                                aria-label={
                                                                    starred
                                                                        ? 'Remove from favorites'
                                                                        : 'Add to favorites'
                                                                }
                                                                className="mt-0.5 rounded p-0.5 text-muted-foreground transition-colors hover:text-foreground"
                                                            >
                                                                <Star
                                                                    className={`size-4 ${
                                                                        starred
                                                                            ? 'fill-amber-400 text-amber-400'
                                                                            : ''
                                                                    }`}
                                                                />
                                                            </button>
                                                            <div className="min-w-0">
                                                                <div className="flex flex-wrap items-center gap-2">
                                                                    <span
                                                                        className={`inline-block size-2 shrink-0 rounded-full ${statusDotClass(server)}`}
                                                                        title={statusBadgeLabel(
                                                                            server,
                                                                        )}
                                                                    />
                                                                    <Link
                                                                        href={`/servers/${server.ulid}`}
                                                                        className="font-semibold text-primary hover:underline"
                                                                    >
                                                                        {
                                                                            server.name
                                                                        }
                                                                    </Link>
                                                                    <span
                                                                        className={`rounded px-1.5 py-0.5 text-[10px] font-medium ${
                                                                            server.sshUnreachable &&
                                                                            server.status ===
                                                                                'ready'
                                                                                ? 'bg-amber-500/15 text-amber-700 dark:text-amber-400'
                                                                                : 'bg-muted text-muted-foreground'
                                                                        }`}
                                                                        title={
                                                                            server
                                                                                .sshUnreachable
                                                                                ?.reason ??
                                                                            undefined
                                                                        }
                                                                    >
                                                                        {statusBadgeLabel(
                                                                            server,
                                                                        )}
                                                                    </span>
                                                                </div>
                                                                <div className="mt-0.5 text-xs text-muted-foreground">
                                                                    {[
                                                                        server.provider ??
                                                                            server.modeLabel,
                                                                        server.region?.toUpperCase(),
                                                                        server.size,
                                                                        server.monthlyCost
                                                                            ? `$${server.monthlyCost}/mo`
                                                                            : null,
                                                                    ]
                                                                        .filter(
                                                                            Boolean,
                                                                        )
                                                                        .join(
                                                                            ' · ',
                                                                        )}
                                                                </div>
                                                                {(
                                                                    server.tags ??
                                                                    []
                                                                ).length > 0 ? (
                                                                    <div className="mt-1 flex flex-wrap gap-1">
                                                                        {server.tags?.map(
                                                                            (
                                                                                tag,
                                                                            ) => (
                                                                                <span
                                                                                    key={
                                                                                        tag
                                                                                    }
                                                                                    className="rounded-full border bg-muted/40 px-2 py-0.5 text-[10px] font-medium text-muted-foreground"
                                                                                >
                                                                                    {
                                                                                        tag
                                                                                    }
                                                                                </span>
                                                                            ),
                                                                        )}
                                                                    </div>
                                                                ) : null}
                                                            </div>
                                                        </div>
                                                    </td>

                                                    {/* 2. IP ADDRESS */}
                                                    <td className="px-4 py-3.5">
                                                        {server.ipv4 ? (
                                                            <div className="inline-flex items-center gap-1.5 font-mono text-xs">
                                                                <span>
                                                                    {
                                                                        server.ipv4
                                                                    }
                                                                </span>
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        copy(
                                                                            server.ipv4 ??
                                                                                '',
                                                                        )
                                                                    }
                                                                    aria-label={`Copy IP ${server.ipv4}`}
                                                                    className="inline-flex items-center gap-1 rounded p-1 text-muted-foreground transition-colors hover:bg-muted hover:text-primary"
                                                                >
                                                                    {copied ===
                                                                    server.ipv4 ? (
                                                                        <>
                                                                            <Check className="size-3.5 text-emerald-600" />
                                                                            <span className="font-sans text-[10px] font-medium text-emerald-600">
                                                                                Copied
                                                                            </span>
                                                                        </>
                                                                    ) : (
                                                                        <Copy className="size-3.5" />
                                                                    )}
                                                                </button>
                                                            </div>
                                                        ) : (
                                                            <span className="text-xs text-muted-foreground">
                                                                —
                                                            </span>
                                                        )}
                                                    </td>

                                                    {/* 3. LIVE HEALTH */}
                                                    <td className="px-4 py-3.5">
                                                        {renderHealthCell(
                                                            server,
                                                        )}
                                                    </td>

                                                    {/* 4. APPS */}
                                                    <td className="px-4 py-3.5 text-xs">
                                                        <Link
                                                            href={`/servers/${server.ulid}`}
                                                            className="inline-flex items-center rounded-md border bg-muted/40 px-2.5 py-1 font-medium text-foreground transition-colors hover:bg-muted"
                                                        >
                                                            {server.appsCount ??
                                                                0}{' '}
                                                            {(server.appsCount ??
                                                                0) === 1
                                                                ? 'app'
                                                                : 'apps'}
                                                        </Link>
                                                    </td>

                                                    {/* 5. UPTIME & BACKUP */}
                                                    <td className="px-4 py-3.5 text-xs">
                                                        <div className="font-medium text-foreground">
                                                            {server.status ===
                                                            'ready'
                                                                ? formatUptime(
                                                                      server.provisionedAt,
                                                                  )
                                                                : '—'}
                                                        </div>
                                                        <div className="mt-0.5 text-[11px] text-muted-foreground">
                                                            {server.lastBackupAt ? (
                                                                <span>
                                                                    Snapshot{' '}
                                                                    {formatRelativeTime(
                                                                        server.lastBackupAt,
                                                                    )}
                                                                </span>
                                                            ) : server.hasBackupSchedule ? (
                                                                <span>
                                                                    Backups
                                                                    scheduled
                                                                </span>
                                                            ) : (
                                                                <span className="rounded bg-muted px-1.5 py-0.5 text-[10px]">
                                                                    Backups off
                                                                </span>
                                                            )}
                                                        </div>
                                                    </td>

                                                    {/* 6. ACTIONS (PINNED RIGHT) */}
                                                    <td className="px-4 py-3.5 text-right">
                                                        <div className="inline-flex items-center gap-1">
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                variant="ghost"
                                                                disabled={
                                                                    consoleDisabled
                                                                }
                                                                onClick={() =>
                                                                    router.visit(
                                                                        `/servers/${server.ulid}?tab=console`,
                                                                    )
                                                                }
                                                                title={
                                                                    consoleDisabled
                                                                        ? `Console unavailable while ${server.statusLabel}`
                                                                        : 'Open Console / SSH'
                                                                }
                                                                aria-label={`Open Console for ${server.name}`}
                                                                className="h-8 w-8 p-0"
                                                            >
                                                                <Terminal className="size-4" />
                                                            </Button>
                                                            {renderOverflowMenu(
                                                                server,
                                                            )}
                                                        </div>
                                                    </td>
                                                </tr>
                                            );
                                        })
                                    )}
                                </tbody>
                            </table>
                        </div>

                        {/* MOBILE / NARROW VIEWPORT CARDS */}
                        <div className="flex flex-col gap-3 md:hidden">
                            {filtered.map((server) => {
                                const busy = isBusyStatus(server.status);
                                const off = isOffStatus(server.status);
                                return (
                                    <div
                                        key={server.ulid}
                                        className="rounded-xl border bg-card p-4 shadow-2xs"
                                    >
                                        <div className="flex items-start justify-between gap-2">
                                            <div className="flex items-center gap-2">
                                                <span
                                                    className={`inline-block size-2.5 rounded-full ${statusDotClass(server)}`}
                                                />
                                                <Link
                                                    href={`/servers/${server.ulid}`}
                                                    className="font-semibold text-primary hover:underline"
                                                >
                                                    {server.name}
                                                </Link>
                                            </div>
                                            <div className="flex items-center gap-1">
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="ghost"
                                                    disabled={busy || off}
                                                    onClick={() =>
                                                        router.visit(
                                                            `/servers/${server.ulid}?tab=console`,
                                                        )
                                                    }
                                                    className="h-8 w-8 p-0"
                                                >
                                                    <Terminal className="size-4" />
                                                </Button>
                                                {renderOverflowMenu(server)}
                                            </div>
                                        </div>
                                        <p className="mt-1 text-xs text-muted-foreground">
                                            {[
                                                server.provider ??
                                                    server.modeLabel,
                                                server.region?.toUpperCase(),
                                                server.size,
                                                server.monthlyCost
                                                    ? `$${server.monthlyCost}/mo`
                                                    : null,
                                            ]
                                                .filter(Boolean)
                                                .join(' · ')}
                                        </p>
                                        <div className="mt-3 flex flex-wrap items-center justify-between gap-2 text-xs">
                                            <span className="font-mono">
                                                {server.ipv4 ?? '—'}
                                            </span>
                                            <span>
                                                {server.appsCount ?? 0} apps
                                            </span>
                                        </div>
                                        <div className="mt-3">
                                            {renderHealthCell(server)}
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    </>
                )}

                {/* FLOATING BULK ACTION BAR */}
                {selected.length > 0 ? (
                    <div className="fixed bottom-6 left-1/2 z-40 flex -translate-x-1/2 flex-wrap items-center gap-2 rounded-full border bg-card px-4 py-2 shadow-lg">
                        <span className="px-2 text-xs font-semibold">
                            {selected.length} selected
                        </span>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            className="h-7 rounded-full text-xs"
                            onClick={() => runBulk('reboot')}
                        >
                            <RefreshCw className="mr-1 size-3" />
                            Restart
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            className="h-7 rounded-full text-xs"
                            onClick={() => runBulk('power-off')}
                        >
                            <Power className="mr-1 size-3" />
                            Power Off
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            className="h-7 rounded-full text-xs"
                            onClick={() => setBulkTagOpen(true)}
                        >
                            <Tag className="mr-1 size-3" />
                            Tag
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant="destructive"
                            className="h-7 rounded-full text-xs"
                            onClick={() => setBulkDeleteOpen(true)}
                        >
                            <Trash2 className="mr-1 size-3" />
                            Delete
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant="ghost"
                            className="h-7 rounded-full text-xs"
                            onClick={() => setSelected([])}
                        >
                            Clear
                        </Button>
                    </div>
                ) : null}

                {/* DELETE CONFIRMATION MODAL */}
                <DestroyServerDialog
                    server={deleteTarget}
                    onClose={() => setDeleteTarget(null)}
                />

                {/* BULK DELETE CONFIRMATION MODAL */}
                <Dialog
                    open={bulkDeleteOpen}
                    onOpenChange={(open) => {
                        if (!open) {
                            setBulkDeleteOpen(false);
                            setBulkDeleteTyped('');
                        }
                    }}
                >
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>
                                Delete {selectedServers.length}{' '}
                                {selectedServers.length === 1
                                    ? 'server'
                                    : 'servers'}
                            </DialogTitle>
                            <DialogDescription>
                                Provider servers are destroyed with all their
                                data; BYO servers are disconnected. This
                                can&apos;t be undone.
                            </DialogDescription>
                        </DialogHeader>
                        {selectedWithApps.length > 0 ? (
                            <>
                                <Alert variant="destructive">
                                    <AlertTriangle className="size-4" />
                                    <AlertTitle>
                                        Some selected servers still have apps
                                        installed
                                    </AlertTitle>
                                    <AlertDescription>
                                        <p>
                                            Remove their apps first, or unselect
                                            these servers:
                                        </p>
                                        <ul className="mt-2 list-disc space-y-1 pl-4">
                                            {selectedWithApps.map((s) => (
                                                <li key={s.ulid}>
                                                    <Link
                                                        href={`/servers/${s.ulid}`}
                                                        className="font-medium underline underline-offset-2"
                                                    >
                                                        {s.name}
                                                    </Link>{' '}
                                                    ({s.appsCount}{' '}
                                                    {s.appsCount === 1
                                                        ? 'app'
                                                        : 'apps'}
                                                    )
                                                </li>
                                            ))}
                                        </ul>
                                    </AlertDescription>
                                </Alert>
                                <DialogFooter>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={() => setBulkDeleteOpen(false)}
                                    >
                                        Close
                                    </Button>
                                </DialogFooter>
                            </>
                        ) : (
                            <form
                                onSubmit={(event) => {
                                    event.preventDefault();
                                    if (
                                        bulkDeleteTyped.trim() !==
                                        bulkDeletePhrase
                                    ) {
                                        return;
                                    }
                                    runBulk('delete', {
                                        confirm_text: bulkDeletePhrase,
                                    });
                                }}
                                className="flex flex-col gap-4"
                            >
                                <ul className="max-h-40 list-disc space-y-1 overflow-y-auto rounded-lg border bg-muted/40 p-3 pl-7 text-xs">
                                    {selectedServers.map((s) => (
                                        <li key={s.ulid} className="font-mono">
                                            {s.name}
                                        </li>
                                    ))}
                                </ul>
                                <div className="grid gap-1.5">
                                    <Label htmlFor="bulk-delete-confirm">
                                        Type{' '}
                                        <span className="font-mono font-semibold">
                                            {bulkDeletePhrase}
                                        </span>{' '}
                                        to confirm
                                    </Label>
                                    <Input
                                        id="bulk-delete-confirm"
                                        value={bulkDeleteTyped}
                                        onChange={(e) =>
                                            setBulkDeleteTyped(e.target.value)
                                        }
                                        placeholder={bulkDeletePhrase}
                                        autoComplete="off"
                                        autoFocus
                                    />
                                </div>
                                <DialogFooter>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={() => setBulkDeleteOpen(false)}
                                    >
                                        Cancel
                                    </Button>
                                    <Button
                                        type="submit"
                                        variant="destructive"
                                        disabled={
                                            bulkDeleteTyped.trim() !==
                                            bulkDeletePhrase
                                        }
                                    >
                                        Delete Servers
                                    </Button>
                                </DialogFooter>
                            </form>
                        )}
                    </DialogContent>
                </Dialog>

                {/* EDIT TAGS MODAL */}
                <Dialog
                    open={tagsTarget !== null}
                    onOpenChange={(open) => !open && setTagsTarget(null)}
                >
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>
                                Edit tags for {tagsTarget?.name}
                            </DialogTitle>
                            <DialogDescription>
                                Comma-separated tags (letters, numbers, dots,
                                dashes).
                            </DialogDescription>
                        </DialogHeader>
                        <form
                            onSubmit={submitTags}
                            className="flex flex-col gap-4"
                        >
                            <Input
                                value={tagsInput}
                                onChange={(e) => setTagsInput(e.target.value)}
                                placeholder="production, web, ams3"
                            />
                            <DialogFooter>
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => setTagsTarget(null)}
                                >
                                    Cancel
                                </Button>
                                <Button type="submit">Save tags</Button>
                            </DialogFooter>
                        </form>
                    </DialogContent>
                </Dialog>

                {/* MOVE TO PROJECT MODAL */}
                <Dialog
                    open={moveTarget !== null}
                    onOpenChange={(open) => !open && setMoveTarget(null)}
                >
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>
                                Move {moveTarget?.name} to Project
                            </DialogTitle>
                            <DialogDescription>
                                Select which project should own this server.
                            </DialogDescription>
                        </DialogHeader>
                        <form
                            onSubmit={submitMoveProject}
                            className="flex flex-col gap-4"
                        >
                            <select
                                value={moveProjectUlid}
                                onChange={(e) =>
                                    setMoveProjectUlid(e.target.value)
                                }
                                className="h-9 rounded-md border bg-background px-3 text-sm"
                            >
                                {projects.map((p) => (
                                    <option key={p.ulid} value={p.ulid}>
                                        {p.name}
                                    </option>
                                ))}
                            </select>
                            <DialogFooter>
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => setMoveTarget(null)}
                                >
                                    Cancel
                                </Button>
                                <Button type="submit">Move server</Button>
                            </DialogFooter>
                        </form>
                    </DialogContent>
                </Dialog>

                {/* BULK TAG MODAL */}
                <Dialog open={bulkTagOpen} onOpenChange={setBulkTagOpen}>
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>
                                Add tag to {selected.length} servers
                            </DialogTitle>
                        </DialogHeader>
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                if (bulkTagValue.trim()) {
                                    runBulk('tag', {
                                        tag: bulkTagValue.trim(),
                                    });
                                }
                            }}
                            className="flex flex-col gap-4"
                        >
                            <Input
                                value={bulkTagValue}
                                onChange={(e) =>
                                    setBulkTagValue(e.target.value)
                                }
                                placeholder="production"
                            />
                            <DialogFooter>
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => setBulkTagOpen(false)}
                                >
                                    Cancel
                                </Button>
                                <Button type="submit">Apply tag</Button>
                            </DialogFooter>
                        </form>
                    </DialogContent>
                </Dialog>
            </div>
        </>
    );
}

ServersIndex.layout = {
    breadcrumbs: [{ title: 'Servers', href: '/servers' }],
};
