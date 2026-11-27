export type DatabaseEngine = 'mysql' | 'postgresql';

export type ConnectedAppBadge = {
    ulid: string;
    name: string;
    typeLabel: string;
    url?: string | null;
    domain?: string | null;
};

export type DatabaseRow = {
    ulid: string;
    name: string;
    engine: DatabaseEngine;
    engineLabel: string;
    host: string;
    port: number;
    users: string[];
    connectedApps?: ConnectedAppBadge[];
};

export type TeamDatabaseRow = DatabaseRow & {
    serverUlid: string;
    serverName: string;
    serverIpv4?: string | null;
    serverSshPort?: number;
    canManage?: boolean;
};

export type DatabaseUserRow = {
    ulid: string;
    username: string;
    engine: DatabaseEngine;
    /** ulids of the databases the user can use */
    databases: string[];
};

export type OneTimePassword = { username: string; password: string };

export type CronJobRow = {
    ulid: string;
    expression: string;
    command: string;
    description: string | null;
    appName: string | null;
};

export type WorkerRow = {
    ulid: string;
    command: string;
    directory: string;
    processes: number;
    appName: string | null;
    applicationUlid: string | null;
};

export type WorkerState =
    | 'running'
    | 'stopped'
    | 'starting'
    | 'fatal'
    | 'unknown';

export type MetricPoint = {
    t: number;
    cpu: number;
    cpuMax: number;
    memoryPercent: number;
    diskPercent: number;
    rxBps: number;
    txBps: number;
};

export type MetricRange = '1h' | '24h' | '7d' | '30d' | '1y';

export type ServiceState = 'active' | 'inactive' | 'failed' | 'unknown';
