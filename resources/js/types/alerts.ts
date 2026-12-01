export type AlertSeverity = 'warning' | 'critical';
export type AlertStatus = 'open' | 'acknowledged' | 'resolved';

export type AlertRow = {
    ulid: string;
    type: 'metric' | 'offline';
    severity: AlertSeverity;
    status: AlertStatus;
    title: string;
    message: string | null;
    occurrences: number;
    openedAt: string;
    lastSeenAt: string;
    acknowledgedAt: string | null;
    acknowledgedBy: string | null;
    resolvedAt: string | null;
    resolvedBy: string | null;
    server: { ulid: string; name: string };
};
