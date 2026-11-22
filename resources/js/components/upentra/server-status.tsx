import { type Status, StatusDot } from '@/components/upentra/status-dot';
import type { ServerStatus } from '@/types/servers';

const toDot: Record<ServerStatus, Status> = {
    pending: 'pending',
    creating: 'running',
    waiting_for_ip: 'running',
    connecting: 'running',
    provisioning: 'running',
    ready: 'ready',
    failed: 'failed',
    offline: 'offline',
    suspended: 'offline',
    deleting: 'running',
    deleted: 'offline',
};

export function ServerStatusDot({
    status,
    label,
}: {
    status: ServerStatus;
    label: string;
}) {
    return <StatusDot status={toDot[status]} label={label} />;
}
