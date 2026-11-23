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
};

export type LatestDeployment = DeploymentSummary & {
    stages: DeploymentStageRow[];
};

export type AppSummary = {
    ulid: string;
    name: string;
    slug: string;
    type: string;
    typeLabel: string;
    repository: string | null;
    branch: string;
    server: { ulid: string; name: string };
    latestStatus: DeploymentState | null;
    url: string | null;
};

export type AppDetail = AppSummary & {
    detectedType: string | null;
    repositoryUrl: string | null;
    repositoryProvider: 'github' | 'git' | 'template';
    template: { name: string; slug: string; version: string } | null;
    autoDeploy: boolean;
    healthCheckPath: string;
    deployKey: string;
    webhookUrl: string;
    serverIp: string | null;
};

export type AppDomain = {
    ulid: string;
    hostname: string;
    kind: 'platform' | 'custom';
    verified: boolean;
    certificateStatus: 'none' | 'pending' | 'issued' | 'failed' | 'cloudflare';
    certificateExpiresAt: string | null;
    failureReason: string | null;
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
