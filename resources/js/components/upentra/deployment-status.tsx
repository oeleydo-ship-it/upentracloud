import { type Status, StatusDot } from '@/components/upentra/status-dot';
import type { DeploymentState } from '@/types/apps';

const toDot: Record<DeploymentState, Status> = {
    queued: 'pending',
    cloning: 'running',
    installing: 'running',
    building: 'running',
    deploying: 'running',
    testing: 'running',
    completed: 'ready',
    failed: 'failed',
    cancelled: 'offline',
};

const labels: Record<DeploymentState, string> = {
    queued: 'Queued',
    cloning: 'Cloning',
    installing: 'Installing',
    building: 'Building',
    deploying: 'Deploying',
    testing: 'Testing',
    completed: 'Live',
    failed: 'Failed',
    cancelled: 'Replaced',
};

/** `live` marks the deploy that is serving traffic; older successful ones read "Succeeded". */
export function DeploymentStatusDot({
    status,
    live = true,
}: {
    status: DeploymentState | null;
    live?: boolean;
}) {
    if (status === null) {
        return <StatusDot status="offline" label="Not deployed yet" />;
    }

    if (status === 'completed' && !live) {
        return <StatusDot status="offline" label="Succeeded" />;
    }

    return <StatusDot status={toDot[status]} label={labels[status]} />;
}

export function deploymentLabel(status: DeploymentState): string {
    return labels[status];
}
