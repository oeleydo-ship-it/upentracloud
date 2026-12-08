import type { StepState } from '@/components/upentra/provisioning-steps';
import type { ServiceState } from '@/types/operate';

export type ServerStatus =
    | 'pending'
    | 'creating'
    | 'waiting_for_ip'
    | 'connecting'
    | 'provisioning'
    | 'ready'
    | 'failed'
    | 'offline'
    | 'suspended'
    | 'deleting'
    | 'deleted';

export type ServerSummary = {
    ulid: string;
    name: string;
    status: ServerStatus;
    statusLabel: string;
    statusStepText?: string | null;
    mode: 'managed' | 'own_provider' | 'byo';
    modeLabel: string;
    provider: string | null;
    region: string | null;
    size: string | null;
    tags?: string[];
    ipv4: string | null;
    monthlyCost?: string | null;
    appsCount?: number;
    databasesCount?: number;
    provisionedAt?: string | null;
    lastBackupAt?: string | null;
    hasBackupSchedule?: boolean;
    latestMetric?: ServerMetric | null;
    /** Set while the server is up but its SSH port doesn't accept connections. */
    sshUnreachable?: { since: string; reason: string | null } | null;
    createdAt: string | null;
};

export type ServerDetail = ServerSummary & {
    ipv6: string | null;
    sshPort: number;
    /** Ports sshd listens on, as the server's agent last reported them. */
    sshdPorts?: number[] | null;
    failedStep: string | null;
    failureReason: string | null;
    provisionedAt: string | null;
    lastSeenAt: string | null;
    hourlyCost?: string | null;
    monthlyCost: string | null;
    publicKey: string | null;
    /** Managed server billed monthly on its own subscription. */
    billedMonthly?: boolean;
    priceMonthly?: string | null;
    /** Waiting for its first payment; created at the provider once paid. */
    awaitingPayment?: boolean;
    serviceStatus: Record<string, ServiceState> | null;
    hasAgent: boolean;
    unreachableSince: string | null;
    postgresInstalled: boolean;
    crontabOutOfSync: boolean;
    workersOutOfSync: boolean;
};

export type ServerStep = { key: string; label: string; state: StepState };

export type ServerTask = {
    ulid: string;
    name: string;
    status: 'pending' | 'running' | 'finished' | 'failed' | 'timed_out';
    exitCode: number | null;
    output: string;
    startedAt: string | null;
    finishedAt: string | null;
};

export type ServerTelemetry = {
    cpuPct: number;
    ramPct: number;
    diskPct: number;
    uptimeLabel: string;
    lastBackupLabel?: string;
    stepMessage?: string;
};

export type ServerItemStatus = 'Active' | 'Deleting' | 'Provisioning' | 'Off';

export type ServerItem = {
    id: string;
    name: string;
    status: ServerItemStatus;
    provider: string;
    region: string;
    planSlug: string;
    monthlyCostUsd: number;
    ipv4: string;
    privateIp?: string;
    appCount: number;
    tags: string[];
    isFavorite?: boolean;
    telemetry: ServerTelemetry;
};

export type ServerActionCallbacks = {
    onOpenConsole: (server: ServerItem) => void;
    onRestart: (server: ServerItem) => void;
    onTogglePower: (server: ServerItem) => void;
    onTakeSnapshot: (server: ServerItem) => void;
    onManageBackups: (server: ServerItem) => void;
    onResizePlan: (server: ServerItem) => void;
    onUpdateTags: (server: ServerItem, tags: string[]) => void;
    onMoveProject: (server: ServerItem, projectUlid: string) => void;
    onForcePowerOff: (server: ServerItem) => void;
    onDeleteServer: (server: ServerItem) => void;
    onBulkAction: (
        action: 'restart' | 'power-off' | 'tag' | 'delete',
        serverIds: string[],
    ) => void;
};

export type ServerMetric = {
    recordedAt: string;
    cpuPercent: number;
    load1: number;
    memoryUsedMb: number;
    memoryTotalMb: number;
    diskUsedGb: number;
    diskTotalGb: number;
};
