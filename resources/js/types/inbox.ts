export type NoticeSeverity = 'critical' | 'warning' | 'info';

export type Notice = {
    ulid: string;
    event: string;
    severity: NoticeSeverity;
    title: string;
    body: string | null;
    url: string | null;
    read: boolean;
    createdAt: string;
};
