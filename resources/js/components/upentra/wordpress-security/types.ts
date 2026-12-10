export type ReadinessState =
    | 'ready'
    | 'checking'
    | 'server_busy'
    | 'deploying'
    | 'server_unavailable'
    | 'not_running'
    | 'cli_unavailable'
    | 'db_unreachable'
    | 'not_installed'
    | 'site_unreachable';

export type Readiness = {
    state: ReadinessState;
    message: string;
    checks?: { key: string; label: string; ok: boolean }[];
};

export type SeverityLevel = 'critical' | 'high' | 'medium' | 'low' | 'info';

export type ScoreCheck = {
    key: string;
    label: string;
    ran: boolean;
    deduction: number;
    detail: string;
};

export type Scan = {
    id: string;
    type: string;
    trigger: string;
    status: 'queued' | 'running' | 'completed' | 'failed' | 'cancelled';
    progress: number;
    stage: string | null;
    summary: {
        open?: number;
        by_severity?: Partial<Record<SeverityLevel, number>>;
        components?: number;
        matched?: number;
        score?: number;
    } | null;
    error: string | null;
    createdAt: string;
    startedAt: string | null;
    finishedAt: string | null;
    durationSeconds: number | null;
};

export type SecurityAction = {
    id: string;
    kind: string;
    target: string | null;
    status: 'queued' | 'running' | 'succeeded' | 'failed';
    message: string | null;
    createdAt: string;
    finishedAt: string | null;
};

export type Overview = {
    readiness: Readiness;
    canManage: boolean;
    score: {
        value: number | null;
        rating: string | null;
        basedOn: number;
        of: number;
        checks: ScoreCheck[];
        scannedAt: string | null;
    };
    cards: {
        activeThreats: number;
        malwareScanned: boolean;
        vulnerabilities: {
            open: number;
            bySeverity: Partial<Record<SeverityLevel, number>>;
        };
        plugins: { installed: number; active: number; of: number };
        lastScan: Scan | null;
        firewall: { active: boolean; plugin: string | null };
        ssl: {
            status: 'valid' | 'expiring' | 'missing';
            expiresAt: string | null;
        };
        core: {
            version: string | null;
            update: string | null;
            checked: boolean;
        };
    };
    inventoryAt: string | null;
    runningScan: Scan | null;
    runningAction: SecurityAction | null;
};

export type Finding = {
    id: string;
    title: string;
    component: string;
    componentType: 'core' | 'plugin' | 'theme';
    componentSlug: string;
    installedVersion: string;
    affected: string[];
    severity: SeverityLevel;
    cve: string | null;
    cveLink: string | null;
    cvssScore: number | null;
    description: string | null;
    remediation: string | null;
    fixedVersion: string | null;
    references: string[];
    advisoryUrl: string | null;
    copyright: unknown[];
    status: 'open' | 'ignored' | 'resolved';
    ignoreReason: string | null;
    detectedAt: string;
    lastSeenAt: string;
    resolvedAt: string | null;
};

export type CatalogPlugin = {
    slug: string;
    name: string;
    developer: string;
    description: string;
    features: string[];
    groups: string[];
    icon: string;
    status: 'not_installed' | 'inactive' | 'active';
    installedVersion: string | null;
    updateVersion: string | null;
    availableVersion: string | null;
    settingsUrl: string | null;
    conflicts: string[];
};

export const SEVERITY_LABELS: Record<SeverityLevel, string> = {
    critical: 'Critical',
    high: 'High',
    medium: 'Medium',
    low: 'Low',
    info: 'Info',
};

export const SEVERITY_CLASSES: Record<SeverityLevel, string> = {
    critical: 'border-transparent bg-halt text-white',
    high: 'border-halt/40 bg-halt/10 text-halt',
    medium: 'border-caution/40 bg-caution/10 text-caution',
    low: 'border-border bg-muted text-muted-foreground',
    info: 'border-border bg-muted text-muted-foreground',
};

export function securityUrl(appUlid: string, path = ''): string {
    return `/apps/${appUlid}/security${path}`;
}

export function formatDate(iso: string | null): string {
    return iso === null
        ? '—'
        : new Date(iso).toLocaleString(undefined, {
              dateStyle: 'medium',
              timeStyle: 'short',
          });
}
