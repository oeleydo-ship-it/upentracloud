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
    mode: 'managed' | 'own_provider' | 'byo';
    modeLabel: string;
    provider: string | null;
    region: string | null;
    size: string | null;
    ipv4: string | null;
    createdAt: string | null;
};

export type ServerDetail = ServerSummary & {
    ipv6: string | null;
    sshPort: number;
    failedStep: string | null;
    failureReason: string | null;
    provisionedAt: string | null;
    lastSeenAt: string | null;
    monthlyCost: string | null;
    publicKey: string | null;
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

export type ServerMetric = {
    recordedAt: string;
    cpuPercent: number;
    load1: number;
    memoryUsedMb: number;
    memoryTotalMb: number;
    diskUsedGb: number;
    diskTotalGb: number;
};
