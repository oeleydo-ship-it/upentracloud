export type StageName =
    | 'cloning'
    | 'installing'
    | 'building'
    | 'deploying'
    | 'testing';

export type StageState = 'pending' | 'running' | 'done' | 'failed' | 'skipped';

export type DeploymentState =
    | 'queued'
    | StageName
    | 'completed'
    | 'failed'
    | 'cancelled';

export type DeploymentStageRow = {
    stage: StageName;
    status: StageState;
    output: string;
};

export type DeploymentSummary = {
    ulid: string;
    status: DeploymentState;
    trigger: 'manual' | 'push' | 'rollback' | 'redeploy' | 'api';
    branch: string;
    commitSha: string | null;
    commitMessage: string | null;
    failureReason: string | null;
    by: string | null;
    createdAt: string | null;
    startedAt: string | null;
    finishedAt: string | null;
    canRollback?: boolean;
    /** The build machine a boosted deploy built on. */
    buildBoost?: BuildBoostUsage | null;
    /** Set when the build ran out of memory and a bigger machine is available. */
    boostRetry?: BoostRetry | null;
};

export type BoostSizeValue = '8gb' | '16gb';

export type BuildBoostUsage = {
    size: string;
    minutes: number;
    cost: string | null;
    outcome: string | null;
};

export type BoostRetry = {
    size: BoostSizeValue;
    estimate: string;
    reason: string | null;
};

export type AppBuildBoost = {
    setting: BoostSizeValue | null;
    sizes: {
        value: BoostSizeValue;
        label: string;
        price: string;
        reason: string | null;
    }[];
    freeMinutesLeft: number;
};

export type LatestDeployment = DeploymentSummary & {
    stages: DeploymentStageRow[];
};

export type AppTemplateInfo = {
    name: string;
    slug: string;
    version: string;
};

export type AppSummary = {
    ulid: string;
    name: string;
    slug: string;
    source?: 'git' | 'template' | string;
    type: string;
    typeLabel: string;
    repository: string | null;
    branch: string;
    template?: AppTemplateInfo | null;
    maintenanceMode?: boolean;
    server: { ulid: string; name: string };
    latestStatus: DeploymentState | null;
    url: string | null;
    uptime?: UptimeSummary;
};

export type UptimeStatus = 'up' | 'down' | 'pending';

/** Website uptime from Upentra's checks of the app's addresses every 5 minutes. */
export type UptimeSummary = {
    status: UptimeStatus;
    uptime30d: number | null;
    responseMs: number | null;
};

export type UptimeReport = UptimeSummary & {
    domains: {
        hostname: string;
        kind: string;
        status: UptimeStatus;
        checkedAt: string | null;
        statusCode: number | null;
        responseMs: number | null;
        error: string | null;
        uptime30d: number | null;
    }[];
    hours: { hour: string; checks: number; upPercent: number | null }[];
    incidents: {
        hostname: string | null;
        openedAt: string;
        resolvedAt: string | null;
        message: string | null;
    }[];
};

export type LaravelDashboardName = 'horizon' | 'pulse';

/** Login for a Laravel dashboard (Horizon, Pulse) that nginx guards on the deployed app. */
export type LaravelDashboard = {
    url: string | null;
    username: string | null;
    hasPassword: boolean;
};

/** How to sign in to a marketplace app; `password` is null for Viewers. */
export type AdminLogin = {
    setup: 'credentials' | 'first_visit';
    url: string | null;
    username: string | null;
    usernameLabel: string;
    password: string | null;
    hasPassword: boolean;
    passwordLabel: string;
    note: string | null;
};

export type AppDetail = AppSummary & {
    /** WordPress or WooCommerce template app: shows the Security tab. */
    wordpress: boolean;
    detectedType: string | null;
    repositoryUrl: string | null;
    repositoryProvider: 'github' | 'git' | 'template';
    /** A private-repository access token is saved (write-only: never the token itself). */
    hasRepositoryToken: boolean;
    template: AppTemplateInfo | null;
    autoDeploy: boolean;
    /** Pushed to the branch while deploys are manual, and not deployed yet. */
    pendingCommit: {
        sha: string;
        shortSha: string;
        message: string | null;
        pushedAt: string | null;
    } | null;
    webDirectory: string | null;
    healthCheckPath: string;
    deployScript: string | null;
    buildCommand: string | null;
    startCommand: string | null;
    buildWith: 'toolchain' | 'docker';
    dockerfilePath: string | null;
    containerPort: number | null;
    phpSupported?: boolean;
    phpMode?: 'native' | 'docker' | 'none';
    phpVersions: string[];
    phpMemoryLimits: string[];
    installedPhpVersions?: string[];
    phpVersion: string | null;
    phpMemoryLimit: string | null;
    clientMaxBodySize: string;
    proxyReadTimeout: number;
    forceHttps: boolean;
    /** "Disable Upentra Preview URL": the free address switched off. */
    previewUrl: PreviewUrlState;
    securityHeaders: boolean;
    maintenanceMode: boolean;
    basicAuthEnabled: boolean;
    basicAuthUser: string | null;
    hasBasicAuthPassword: boolean;
    appPath: string;
    composeProject: string | null;
    database?: {
        connection: string | null;
        host: string | null;
        port: string | null;
        database: string | null;
        username: string | null;
        password: string | null;
    } | null;
    adminLogin?: AdminLogin | null;
    deployKey: string;
    webhookUrl: string;
    serverIp: string | null;
    laravelServices?: {
        queue: boolean;
        horizon: boolean;
        reverb: boolean;
        reverbPort: number | null;
    };
    laravelDashboards?: Record<LaravelDashboardName, LaravelDashboard | null>;
    laravelPlugins?: string[];
    laravelPluginCatalog?: {
        package: string;
        name: string;
        description: string;
        installed: boolean;
    }[];
};

export type AppContainerRow = {
    id: string;
    name: string;
    image: string;
    status: string;
    state: string;
    ports: string;
};

export type PreviewUrlState = {
    disabled: boolean;
    /** Only with a verified custom domain that has HTTPS. */
    canDisable: boolean;
    /** Why it can't be turned on, when canDisable is false. */
    reason: string | null;
};

export type AppDomain = {
    ulid: string;
    hostname: string;
    kind: 'platform' | 'custom';
    verified: boolean;
    certificateStatus: 'none' | 'pending' | 'issued' | 'failed' | 'cloudflare';
    certificateExpiresAt: string | null;
    failureReason: string | null;
    /** DNS resolved to Cloudflare's proxy (orange cloud) at the last verification. */
    behindCloudflare: boolean;
    /** TXT record that proves ownership of a proxied domain, while unverified. */
    txtRecord: { name: string; value: string } | null;
};

export type EnvVariable = {
    key: string;
    value: string | null;
    masked: boolean;
};

export type Option = { value: string; label: string };

export const STAGE_LABELS: Record<StageName, string> = {
    cloning: 'Cloning',
    installing: 'Installing',
    building: 'Building',
    deploying: 'Deploying',
    testing: 'Testing',
};

export const RUNNING_STATES: DeploymentState[] = [
    'queued',
    'cloning',
    'installing',
    'building',
    'deploying',
    'testing',
];
