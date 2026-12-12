import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { CronPanel } from '@/components/upentra/cron-panel';
import type { CronApp } from '@/components/upentra/cron-panel';
import { SecurityPanel } from '@/components/upentra/wordpress-security/security-panel';
import type { CronJobRow } from '@/types/operate';
import { postJson } from '@/lib/json-request';
import { useLiveEcho } from '@/lib/realtime';
import {
    AppWindow,
    ArrowLeft,
    Box,
    Check,
    CheckCircle2,
    ChevronDown,
    ChevronRight,
    Copy,
    Database,
    Download,
    ExternalLink,
    FileText,
    GitCommitHorizontal,
    Globe,
    HardDrive,
    Lock,
    PauseCircle,
    Pencil,
    Play,
    Power,
    RefreshCw,
    RotateCw,
    Server as ServerIcon,
    Settings as SettingsIcon,
    Shield,
    Sparkles,
    Star,
    Terminal,
    Wrench,
} from 'lucide-react';
import type { FormEvent } from 'react';
import { useEffect, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { AdminLoginCard } from '@/components/upentra/admin-login-card';
import { AiDeploymentAssistant } from '@/components/upentra/ai-deployment-assistant';
import {
    CloneSiteDialog,
    type CloneServerOption,
} from '@/components/upentra/clone-site-dialog';
import { DeploymentLog } from '@/components/upentra/deployment-log';
import { DeploymentStatusDot } from '@/components/upentra/deployment-status';
import { DomainsPanel } from '@/components/upentra/domains-panel';
import { UptimeCard } from '@/components/upentra/uptime';
import { EnvEditor } from '@/components/upentra/env-editor';
import { LaravelStackCard } from '@/components/upentra/laravel-stack-card';
import { PlanLimitAlert } from '@/components/upentra/plan-limit-alert';
import { RepositoryDialog } from '@/components/upentra/repository-dialog';
import type { QuotaStatus } from '@/components/upentra/plan-limit-alert';
import { StatusDot } from '@/components/upentra/status-dot';
import { TaskLog } from '@/components/upentra/task-log';
import { useClipboard } from '@/hooks/use-clipboard';
import { useFavorites } from '@/hooks/use-favorites';
import { cn } from '@/lib/utils';
import { RUNNING_STATES } from '@/types/apps';
import type {
    AppBuildBoost,
    AppContainerRow,
    AppDetail,
    BoostRetry,
    BuildBoostUsage,
    AppDomain,
    DeploymentSummary,
    EnvVariable,
    LatestDeployment,
    Option,
    StageName,
    UptimeReport,
} from '@/types/apps';

type Tab =
    | 'deployments'
    | 'runtime'
    | 'logs'
    | 'console'
    | 'environment'
    | 'domains'
    | 'cron'
    | 'security'
    | 'settings';

const TABS: { key: Tab; label: string }[] = [
    { key: 'deployments', label: 'Deployments' },
    { key: 'runtime', label: 'Runtime & Containers' },
    { key: 'logs', label: 'Runtime Logs' },
    { key: 'console', label: 'Console' },
    { key: 'environment', label: 'Environment' },
    { key: 'domains', label: 'Domains' },
    { key: 'cron', label: 'Cron' },
    { key: 'security', label: 'Security' },
    { key: 'settings', label: 'Settings' },
];

const UPLOAD_SIZES: { value: string; label: string }[] = [
    { value: '16m', label: '16 MB' },
    { value: '32m', label: '32 MB' },
    { value: '64m', label: '64 MB (Default)' },
    { value: '128m', label: '128 MB' },
    { value: '256m', label: '256 MB' },
    { value: '512m', label: '512 MB' },
    { value: '1024m', label: '1 GB (1024 MB)' },
];

const LOG_SOURCES: { value: string; label: string }[] = [
    { value: 'container', label: 'Application / Container Output' },
    { value: 'nginx_error', label: 'Nginx Error Log' },
    { value: 'nginx_access', label: 'Nginx Access Log' },
];

const triggerLabel: Record<DeploymentSummary['trigger'], string> = {
    manual: 'Manual',
    push: 'Push',
    rollback: 'Rollback',
    redeploy: 'Redeploy',
    api: 'API',
};

function initialTabFromUrl(): Tab {
    if (typeof window === 'undefined') {
        return 'deployments';
    }
    const raw = new URLSearchParams(window.location.search).get('tab');
    return TABS.some((t) => t.key === raw) ? (raw as Tab) : 'deployments';
}

type AppCron = {
    serverUlid: string;
    serverName: string;
    jobs: CronJobRow[];
    presets: Record<string, string>;
    app: CronApp;
    laravelApps: { ulid: string; name: string; hasScheduler?: boolean }[];
    outOfSync: boolean;
    canManage: boolean;
};

function duration(d: DeploymentSummary): string {
    if (!d.startedAt || !d.finishedAt) {
        return '—';
    }

    const seconds = Math.max(
        0,
        Math.round(
            (new Date(d.finishedAt).getTime() -
                new Date(d.startedAt).getTime()) /
                1000,
        ),
    );

    return seconds < 60
        ? `${seconds}s`
        : `${Math.floor(seconds / 60)}m ${seconds % 60}s`;
}

function when(value: string | null): string {
    return value
        ? new Date(value).toLocaleString(undefined, {
              dateStyle: 'medium',
              timeStyle: 'short',
          })
        : '—';
}

type StagingInfo = {
    role: 'staging' | 'live' | 'restricted';
    live?: string; site?: string; status?: string; url?: string;
    candidate?: string; commit?: string;
    fields?: {key: string; label: string; required: boolean}[];
};

function SiteStaging({ info, app, create, deploy }: {
    info: StagingInfo; app: AppDetail; create: boolean; deploy: boolean;
}) {
    const [expanded, setExpanded] = useState(false);
    const form = useForm({ values: {} as Record<string, string> });
    const promotion = useForm({ deployment: '' });
    const errors = usePage().props.errors as Record<string, string>;
    if (info.role === 'restricted' || (info.role === 'live' && !info.site && !create)) return null;
    return (
        <section className="space-y-2 rounded-xl border bg-card p-4 text-sm">
            <h2 className="font-semibold">{info.role === 'staging' ? 'Staging site' : 'Staging and live'}</h2>
            {info.role === 'staging' ? <p>Deploy and test changes here. {info.live && (
                <Link className="underline" href={`/apps/${info.live}`}>Open live app to promote a release</Link>
            )}</p> : info.site ? <>
                <p>Latest staging deployment: {info.status ?? 'awaiting first deployment'} {info.commit && <code>{info.commit.slice(0, 8)}</code>}</p>
                <div className="flex flex-wrap items-center gap-4">
                    <Link className="underline" href={`/apps/${info.site}`}>Manage staging</Link>
                    {info.url && info.status === 'completed' && <a href={info.url} className="underline" target="_blank" rel="noreferrer">Preview site</a>}
                    {deploy && info.candidate && <Button size="sm" disabled={promotion.processing} onClick={() => {
                        promotion.transform(() => ({deployment: info.candidate!}));
                        promotion.post(`/apps/${app.ulid}/staging/promote`);
                    }}>Promote to live</Button>}
                </div>
                <p className="text-xs text-muted-foreground">{app.template
                    ? 'Promotion deploys the staged Compose and PHP configuration with live credentials. Each site keeps its own database and uploads.'
                    : 'Promotion deploys the tested Git commit with the live site’s settings.'}</p>
            </> : <>
                <p>Preview changes on a separate URL before deploying to live.</p>
                {expanded ? <form className="space-y-3" onSubmit={event => {
                    event.preventDefault(); form.post(`/apps/${app.ulid}/staging`);
                }}>
                    <p>Staging uses another app slot on this server. Creating it turns off automatic deployments on the live site.</p>
                    {info.fields?.map(field => <label className="block" key={field.key}>{field.label}
                        <Input autoComplete="off" required={field.required} value={form.data.values[field.key] ?? ''} onChange={e => form.setData('values', {...form.data.values, [field.key]: e.target.value})}/>
                        <InputError message={errors[`values.${field.key}`]} />
                    </label>)}
                    <Button size="sm" disabled={form.processing}>{form.processing ? 'Creating staging site…' : 'Create staging site'}</Button>
                </form> : <Button size="sm" variant="outline" onClick={() => setExpanded(true)}>Set up staging</Button>}
            </>}
            <InputError message={errors.staging ?? errors.server ?? errors.apps ?? errors.plan ?? errors.deploys ?? errors.repository_full_name ?? Object.values(errors)[0]} />
        </section>
    );
}

export default function ShowApp({
    app,
    staging,
    latestDeployment,
    deployments,
    domains,
    uptime = null,
    environment,
    types,
    can,
    cron = null,
    deployQuota = null,
    domainQuota = null,
    buildBoost = null,
    cloneServers = [],
    aiAssistantAvailable = false,
}: {
    app: AppDetail;
    staging: StagingInfo;
    latestDeployment: LatestDeployment | null;
    deployments: DeploymentSummary[];
    domains: AppDomain[];
    uptime?: UptimeReport | null;
    environment: EnvVariable[];
    types: Option[];
    cron?: AppCron | null;
    deployQuota?: QuotaStatus | null;
    domainQuota?: QuotaStatus | null;
    buildBoost?: AppBuildBoost | null;
    cloneServers?: CloneServerOption[];
    aiAssistantAvailable?: boolean;
    can: {
        create?: boolean;
        update: boolean;
        deploy: boolean;
        manageDomains: boolean;
        delete: boolean;
    };
}) {
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const [tab, setTab] = useState<Tab>(() => initialTabFromUrl());
    const changeTab = (next: Tab) => {
        setTab(next);
        const url = new URL(window.location.href);
        url.searchParams.set('tab', next);
        window.history.replaceState(window.history.state, '', url);
    };

    const { isFavorite, toggleFavorite } = useFavorites();
    const [copiedDb, copyDb] = useClipboard();
    const [autoDbLoading, setAutoDbLoading] = useState(false);
    const [cloneOpen, setCloneOpen] = useState(false);
    const [repositoryOpen, setRepositoryOpen] = useState(false);
    const favId = `app:${app.ulid}`;
    const starred = isFavorite(favId);

    // Live chunks received since `latestDeployment` was last loaded, by stage.
    const [live, setLive] = useState<Partial<Record<StageName, string>>>({});
    useEffect(() => setLive({}), [latestDeployment]);
    const running =
        latestDeployment !== null &&
        RUNNING_STATES.includes(latestDeployment.status);
    const isLive = latestDeployment?.status === 'completed';
    const reloadProps = {
        only: ['app', 'latestDeployment', 'deployments', 'domains'],
    };

    // Updates check state
    type UpdateStatus = {
        checkedAt: string;
        updateAvailable: boolean;
        summary: string;
        templateUpdate: {
            currentVersion: string;
            latestVersion: string;
            hasUpdate: boolean;
        } | null;
        images: {
            container: string;
            image: string;
            localDigest: string | null;
            remoteDigest: string | null;
            hasUpdate: boolean;
        }[];
        gitBehind: number;
    };
    const [updateInfo, setUpdateInfo] = useState<UpdateStatus | null>(null);
    const [checkingUpdates, setCheckingUpdates] = useState<boolean>(false);
    const [applyingUpdates, setApplyingUpdates] = useState<boolean>(false);
    const [updateError, setUpdateError] = useState<string | null>(null);
    const [showCompletedLog, setShowCompletedLog] = useState<boolean>(false);

    // Runtime containers state
    const [containers, setContainers] = useState<AppContainerRow[]>([]);
    const [diskUsage, setDiskUsage] = useState<string | null>(null);
    const [usesDocker, setUsesDocker] = useState<boolean>(
        app.composeProject !== null,
    );
    const [containersLoading, setContainersLoading] = useState<boolean>(false);
    const [containersError, setContainersError] = useState<string | null>(null);

    // Runtime logs state
    const [logSource, setLogSource] = useState<string>('container');
    const [logContent, setLogContent] = useState<string>('');
    const [logLoading, setLogLoading] = useState<boolean>(false);
    const [logError, setLogError] = useState<string | null>(null);

    // Console state
    const defaultCmd =
        app.template?.slug === 'wordpress'
            ? 'php -v && ls -la /var/www/html/wp-content'
            : app.type === 'laravel'
              ? 'php artisan about'
              : 'pwd && ls -la';
    const [consoleCmd, setConsoleCmd] = useState<string>(defaultCmd);
    const [consoleOut, setConsoleOut] = useState<string>('');
    const [consoleRunning, setConsoleRunning] = useState<boolean>(false);

    useLiveEcho<{ deploymentUlid: string; stage: StageName; chunk: string }>(
        `apps.${app.ulid}`,
        '.DeploymentOutput',
        (event) => {
            if (event.deploymentUlid === latestDeployment?.ulid) {
                setLive((prev) => ({
                    ...prev,
                    [event.stage]: (prev[event.stage] ?? '') + event.chunk,
                }));
            }
        },
        [app.ulid, latestDeployment?.ulid],
    );
    useLiveEcho(
        `apps.${app.ulid}`,
        ['.DeploymentStageChanged', '.DeploymentStatusChanged'],
        () => router.reload(reloadProps),
        [app.ulid],
    );

    // Fallback while a deploy runs, in case the websocket isn't connected.
    useEffect(() => {
        if (!running) {
            return;
        }

        const timer = window.setInterval(
            () => router.reload(reloadProps),
            5000,
        );

        return () => window.clearInterval(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [running]);

    // A deleted app's page 404s on refresh: go to the list instead.
    useEffect(() => {
        const stop = router.on('httpException', (event) => {
            if (event.detail.response.status === 404) {
                event.preventDefault();
                router.visit('/apps', { replace: true });
            }
        });

        return () => {
            stop();
            router.cancelAll({ async: true, prefetch: false, sync: false });
        };
    }, []);

    const fetchContainers = async () => {
        setContainersLoading(true);
        setContainersError(null);
        try {
            const res = await fetch(`/apps/${app.ulid}/containers`, {
                headers: { Accept: 'application/json' },
            });
            const json = (await res.json()) as {
                containers?: AppContainerRow[];
                diskUsage?: string | null;
                usesDocker?: boolean;
                error?: string;
            };
            if (!res.ok) {
                setContainersError(
                    json.error ?? 'Could not inspect runtime containers.',
                );
            } else {
                setContainers(json.containers ?? []);
                setDiskUsage(json.diskUsage ?? null);
                setUsesDocker(Boolean(json.usesDocker));
                if (json.error) {
                    setContainersError(json.error);
                }
            }
        } catch {
            setContainersError('Network error while checking containers.');
        } finally {
            setContainersLoading(false);
        }
    };

    const fetchLogs = async (source: string) => {
        setLogLoading(true);
        setLogError(null);
        try {
            const res = await fetch(
                `/apps/${app.ulid}/logs?source=${encodeURIComponent(source)}&lines=200`,
                { headers: { Accept: 'application/json' } },
            );
            const json = (await res.json()) as {
                content?: string;
                error?: string;
            };
            if (!res.ok) {
                setLogError(json.error ?? 'Could not fetch application logs.');
            } else {
                setLogContent(json.content ?? '');
            }
        } catch {
            setLogError('Network error while reading application logs.');
        } finally {
            setLogLoading(false);
        }
    };

    useEffect(() => {
        if (tab === 'runtime') {
            void fetchContainers();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [tab, app.ulid]);

    const checkForUpdates = async () => {
        setCheckingUpdates(true);
        setUpdateError(null);
        try {
            const res = await fetch(`/apps/${app.ulid}/updates`, {
                headers: { Accept: 'application/json' },
            });
            const json = (await res.json()) as UpdateStatus & {
                error?: string;
            };
            if (!res.ok) {
                setUpdateError(json.error ?? 'Could not check for updates.');
            } else {
                setUpdateInfo(json);
            }
        } catch {
            setUpdateError('Network error while checking for updates.');
        } finally {
            setCheckingUpdates(false);
        }
    };

    const applyUpdates = () => {
        setApplyingUpdates(true);
        router.post(
            `/apps/${app.ulid}/updates/apply`,
            {},
            {
                preserveScroll: true,
                onSuccess: () => {
                    void checkForUpdates();
                },
                onFinish: () => setApplyingUpdates(false),
            },
        );
    };

    useEffect(() => {
        if (isLive && tab === 'deployments' && updateInfo === null) {
            void checkForUpdates();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [isLive, tab, app.ulid]);

    useEffect(() => {
        if (tab === 'logs') {
            void fetchLogs(logSource);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [tab, logSource, app.ulid]);

    const powerAction = (action: 'restart' | 'stop' | 'start' | 'pull') => {
        router.post(
            `/apps/${app.ulid}/power`,
            { action },
            {
                preserveScroll: true,
                onSuccess: () => {
                    if (tab === 'runtime') {
                        void fetchContainers();
                    }
                },
            },
        );
    };

    const toggleMaintenanceQuick = () => {
        router.patch(
            `/apps/${app.ulid}`,
            { maintenance_mode: !app.maintenanceMode },
            { preserveScroll: true },
        );
    };

    const runConsole = async (cmdOverride?: string) => {
        const command = (cmdOverride ?? consoleCmd).trim();
        if (!command) {
            return;
        }
        setConsoleRunning(true);
        try {
            const { ok, data: json } = await postJson<{
                output?: string;
                exitCode?: number;
                error?: string;
            }>(`/apps/${app.ulid}/console`, { command });
            const header = `$ ${command}\n`;
            if (!ok) {
                setConsoleOut(
                    (prev) =>
                        `${prev}${prev ? '\n' : ''}${header}Error: ${json.error ?? 'Command failed.'}\n`,
                );
            } else {
                setConsoleOut(
                    (prev) =>
                        `${prev}${prev ? '\n' : ''}${header}${json.output || `(exit ${json.exitCode ?? 0})`}\n`,
                );
            }
        } catch {
            setConsoleOut((prev) => `${prev}\n$ ${command}\nNetwork error.\n`);
        } finally {
            setConsoleRunning(false);
        }
    };

    const consolePresets =
        app.template?.slug === 'wordpress'
            ? [
                  {
                      label: 'PHP & Upload Limits',
                      cmd: 'php -i | grep -E "upload_max_filesize|post_max_size|memory_limit"',
                  },
                  {
                      label: 'List Plugins',
                      cmd: 'ls -la /var/www/html/wp-content/plugins',
                  },
                  {
                      label: 'List Themes',
                      cmd: 'ls -la /var/www/html/wp-content/themes',
                  },
                  { label: 'Disk Space', cmd: 'df -h' },
              ]
            : app.type === 'laravel'
              ? [
                    { label: 'Artisan About', cmd: 'php artisan about' },
                    {
                        label: 'Migration Status',
                        cmd: 'php artisan migrate:status',
                    },
                    {
                        label: 'Clear Caches',
                        cmd: 'php artisan optimize:clear',
                    },
                    { label: 'Disk Space', cmd: 'df -h .' },
                ]
              : [
                    { label: 'Working Directory', cmd: 'pwd && ls -la' },
                    { label: 'Environment Check', cmd: 'uname -a' },
                    { label: 'Disk Space', cmd: 'df -h' },
                ];

    const wpAdminUrl =
        app.template?.slug === 'wordpress' && app.url
            ? `${app.url.replace(/\/$/, '')}/wp-admin`
            : null;

    return (
        <>
            <Head title={app.name} />
            <div className="mx-auto flex w-full max-w-[1440px] flex-1 flex-col gap-6 p-6 lg:p-8">
                <div>
                    <Link
                        href="/apps"
                        className="inline-flex items-center gap-1.5 text-xs font-medium text-muted-foreground transition-colors hover:text-foreground"
                    >
                        <ArrowLeft className="size-3.5" />
                        Back to App Platform
                    </Link>
                </div>

                <header className="flex flex-wrap items-start justify-between gap-4">
                    <div className="flex min-w-0 flex-col gap-2">
                        <div className="flex flex-wrap items-center gap-2.5">
                            <AppWindow className="size-6 text-primary" />
                            <h1 className="text-2xl font-bold tracking-tight lg:text-3xl">
                                {app.name}
                            </h1>
                            <button
                                type="button"
                                onClick={() =>
                                    toggleFavorite({
                                        id: favId,
                                        title: app.name,
                                        href: `/apps/${app.ulid}`,
                                        kind: 'app',
                                    })
                                }
                                aria-label={
                                    starred
                                        ? 'Remove from favorites'
                                        : 'Add to favorites'
                                }
                                className="rounded-full p-1.5 text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                            >
                                <Star
                                    className={`size-4 ${
                                        starred
                                            ? 'fill-amber-400 text-amber-400'
                                            : ''
                                    }`}
                                />
                            </button>

                            {app.maintenanceMode ? (
                                <span className="inline-flex items-center gap-1 rounded-full bg-amber-500/15 px-2.5 py-0.5 text-xs font-medium text-amber-700 dark:text-amber-400">
                                    <Wrench className="size-3" />
                                    Maintenance Mode
                                </span>
                            ) : null}

                            {app.basicAuthEnabled ? (
                                <span className="inline-flex items-center gap-1 rounded-full bg-primary/10 px-2.5 py-0.5 text-xs font-medium text-primary">
                                    <Lock className="size-3" />
                                    Password Protected
                                </span>
                            ) : null}
                        </div>

                        <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                            <DeploymentStatusDot
                                status={latestDeployment?.status ?? null}
                            />
                            <span>·</span>
                            <span className="font-medium text-foreground">
                                {app.typeLabel}
                            </span>
                            <span>·</span>
                            {app.template ? (
                                <Link
                                    href={`/marketplace/${app.template.slug}`}
                                    className="font-medium text-primary hover:underline"
                                >
                                    Installed from {app.template.name}{' '}
                                    {app.template.version}
                                </Link>
                            ) : (
                                <span className="inline-flex flex-wrap items-center gap-x-1.5">
                                    <span className="font-mono">
                                        {app.repository}
                                    </span>
                                    <span>({app.branch})</span>
                                    {can.update ? (
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setRepositoryOpen(true)
                                            }
                                            className="inline-flex items-center gap-1 font-medium text-primary hover:underline"
                                        >
                                            <Pencil className="size-3" />
                                            Change
                                        </button>
                                    ) : null}
                                </span>
                            )}
                            {!app.template ? (
                                <>
                                    <span>·</span>
                                    <button
                                        type="button"
                                        onClick={() => changeTab('settings')}
                                        title={
                                            app.autoDeploy
                                                ? `Every push to ${app.branch} deploys. Change this in Settings.`
                                                : `Pushes to ${app.branch} wait for Deploy now. Change this in Settings.`
                                        }
                                        className="font-medium text-foreground hover:underline"
                                    >
                                        {app.autoDeploy
                                            ? 'Deploys: Automatic on push'
                                            : 'Deploys: Manual'}
                                    </button>
                                </>
                            ) : null}
                            <span>·</span>
                            <Link
                                href={`/servers/${app.server.ulid}`}
                                className="inline-flex items-center gap-1 font-medium text-primary hover:underline"
                            >
                                <ServerIcon className="size-3.5" />
                                {app.server.name}
                            </Link>
                        </div>

                        {app.url ? (
                            <div className="mt-0.5 flex flex-wrap items-center gap-4">
                                <a
                                    href={app.url}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="inline-flex w-fit items-center gap-1.5 font-mono text-sm font-medium text-primary hover:underline"
                                >
                                    {app.url.replace(/^https?:\/\//, '')}
                                    <ExternalLink
                                        className="size-3.5"
                                        aria-hidden
                                    />
                                </a>
                                {wpAdminUrl ? (
                                    <a
                                        href={wpAdminUrl}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="inline-flex items-center gap-1 rounded-md border bg-card px-2.5 py-0.5 text-xs font-medium text-foreground hover:bg-muted"
                                    >
                                        WP Admin ↗
                                    </a>
                                ) : null}
                            </div>
                        ) : null}
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        {can.deploy || can.update || can.create ? (
                            <DropdownMenu>
                                <DropdownMenuTrigger asChild>
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        className="rounded-full px-4"
                                    >
                                        Actions
                                        <ChevronDown className="ml-1.5 size-3.5" />
                                    </Button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent
                                    align="end"
                                    className="w-56"
                                >
                                    {can.deploy ? (
                                        <>
                                            <DropdownMenuItem
                                                onClick={() =>
                                                    powerAction('restart')
                                                }
                                                className="cursor-pointer"
                                            >
                                                <RotateCw className="mr-2 size-4" />
                                                Restart Application
                                            </DropdownMenuItem>
                                            {app.composeProject ? (
                                                <>
                                                    <DropdownMenuItem
                                                        onClick={() =>
                                                            powerAction('pull')
                                                        }
                                                        className="cursor-pointer"
                                                    >
                                                        <Download className="mr-2 size-4" />
                                                        Pull &amp; Update Images
                                                    </DropdownMenuItem>
                                                    <DropdownMenuItem
                                                        onClick={() =>
                                                            powerAction('stop')
                                                        }
                                                        className="cursor-pointer"
                                                    >
                                                        <PauseCircle className="mr-2 size-4" />
                                                        Stop Containers
                                                    </DropdownMenuItem>
                                                    <DropdownMenuItem
                                                        onClick={() =>
                                                            powerAction('start')
                                                        }
                                                        className="cursor-pointer"
                                                    >
                                                        <Play className="mr-2 size-4" />
                                                        Start Containers
                                                    </DropdownMenuItem>
                                                </>
                                            ) : null}
                                            <DropdownMenuSeparator />
                                        </>
                                    ) : null}
                                    {can.update ? (
                                        <>
                                            <DropdownMenuItem
                                                onClick={toggleMaintenanceQuick}
                                                className="cursor-pointer"
                                            >
                                                <Wrench className="mr-2 size-4" />
                                                {app.maintenanceMode
                                                    ? 'Disable Maintenance Mode'
                                                    : 'Enable Maintenance Mode'}
                                            </DropdownMenuItem>
                                            <DropdownMenuItem
                                                onClick={() =>
                                                    changeTab('console')
                                                }
                                                className="cursor-pointer"
                                            >
                                                <Terminal className="mr-2 size-4" />
                                                Open App Console
                                            </DropdownMenuItem>
                                        </>
                                    ) : null}
                                    {can.create && cloneServers.length > 0 ? (
                                        <>
                                            <DropdownMenuSeparator />
                                            <DropdownMenuItem
                                                onClick={() =>
                                                    setCloneOpen(true)
                                                }
                                                className="cursor-pointer"
                                            >
                                                <Copy className="mr-2 size-4" />
                                                Clone Site
                                            </DropdownMenuItem>
                                        </>
                                    ) : null}
                                    <DropdownMenuSeparator />
                                    <DropdownMenuItem
                                        onClick={() => changeTab('logs')}
                                        className="cursor-pointer"
                                    >
                                        <FileText className="mr-2 size-4" />
                                        View Runtime Logs
                                    </DropdownMenuItem>
                                    <DropdownMenuItem
                                        onClick={() => changeTab('settings')}
                                        className="cursor-pointer"
                                    >
                                        <SettingsIcon className="mr-2 size-4" />
                                        Application Settings
                                    </DropdownMenuItem>
                                    {can.deploy && isLive ? (
                                        <>
                                            <DropdownMenuSeparator />
                                            <DropdownMenuItem
                                                onClick={() =>
                                                    router.post(
                                                        `/apps/${app.ulid}/deployments`,
                                                        {},
                                                        {
                                                            preserveScroll: true,
                                                        },
                                                    )
                                                }
                                                className="cursor-pointer"
                                            >
                                                <RefreshCw className="mr-2 size-4" />
                                                Force Redeploy
                                            </DropdownMenuItem>
                                        </>
                                    ) : null}
                                </DropdownMenuContent>
                            </DropdownMenu>
                        ) : null}

                        {can.deploy && isLive ? (
                            updateInfo?.updateAvailable ? (
                                <Button
                                    size="sm"
                                    className="rounded-full px-4"
                                    disabled={applyingUpdates}
                                    onClick={applyUpdates}
                                >
                                    <Download className="mr-1.5 size-3.5" />
                                    {applyingUpdates
                                        ? 'Updating…'
                                        : 'Update Now'}
                                </Button>
                            ) : (
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    className="rounded-full px-4"
                                    disabled={checkingUpdates}
                                    onClick={() => void checkForUpdates()}
                                >
                                    <RefreshCw
                                        className={`mr-1.5 size-3.5 ${checkingUpdates ? 'animate-spin' : ''}`}
                                    />
                                    {checkingUpdates
                                        ? 'Checking…'
                                        : 'Check Updates'}
                                </Button>
                            )
                        ) : null}

                        {can.deploy && !isLive ? (
                            <Button
                                size="sm"
                                className="rounded-full px-4"
                                onClick={() =>
                                    router.post(
                                        `/apps/${app.ulid}/deployments`,
                                        {},
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                Deploy now
                            </Button>
                        ) : null}
                    </div>
                </header>

                {/* A deploy refused for the plan comes back under `plan` (the Domains tab shows its own). */}
                {tab !== 'domains' ? (
                    <PlanLimitAlert
                        message={errors.plan}
                        quota={deployQuota?.reached ? deployQuota : null}
                    />
                ) : null}

                {app.pendingCommit && !app.autoDeploy ? (
                    <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-primary/30 bg-primary/5 px-4 py-3 text-sm">
                        <div className="flex min-w-0 items-center gap-2">
                            <GitCommitHorizontal className="size-4 shrink-0 text-primary" />
                            <span className="min-w-0 truncate">
                                New commit on{' '}
                                <span className="font-medium">
                                    {app.branch}
                                </span>
                                :{' '}
                                {app.pendingCommit.message ? (
                                    <span className="font-medium">
                                        {app.pendingCommit.message}
                                    </span>
                                ) : null}{' '}
                                <span className="font-mono text-xs text-muted-foreground">
                                    {app.pendingCommit.shortSha}
                                </span>
                            </span>
                        </div>
                        {can.deploy ? (
                            <Button
                                size="sm"
                                className="rounded-full px-4"
                                onClick={() =>
                                    router.post(
                                        `/apps/${app.ulid}/deployments`,
                                        {},
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                Deploy now
                            </Button>
                        ) : null}
                    </div>
                ) : null}

                <SiteStaging info={staging} app={app} create={Boolean(can.create && can.update && can.deploy)} deploy={can.deploy} />
                {errors.runtime || errors.settings ? (
                    <InputError message={errors.runtime ?? errors.settings} />
                ) : null}

                <div className="flex flex-col gap-6">
                    <div
                        role="tablist"
                        aria-label="App sections"
                        className="flex gap-1 overflow-x-auto overflow-y-hidden border-b"
                    >
                        {TABS.filter(
                            (t) => t.key !== 'security' || app.wordpress,
                        ).map((t) => (
                            <button
                                key={t.key}
                                id={`tab-${t.key}`}
                                type="button"
                                role="tab"
                                aria-selected={tab === t.key}
                                aria-controls={`panel-${t.key}`}
                                onClick={() => changeTab(t.key)}
                                className={cn(
                                    '-mb-px border-b-2 px-3.5 py-2.5 text-sm whitespace-nowrap transition-colors',
                                    tab === t.key
                                        ? 'border-primary font-semibold text-primary'
                                        : 'border-transparent text-muted-foreground hover:text-foreground',
                                )}
                            >
                                {t.key === 'deployments' && isLive
                                    ? 'Overview & Updates'
                                    : t.label}
                            </button>
                        ))}
                    </div>

                    <div
                        role="tabpanel"
                        id={`panel-${tab}`}
                        aria-labelledby={`tab-${tab}`}
                    >
                        {/* OVERVIEW / DEPLOYMENTS TAB */}
                        {tab === 'deployments' ? (
                            <div className="flex flex-col gap-6">
                                {uptime ? (
                                    <UptimeCard
                                        uptime={uptime}
                                        appUlid={app.ulid}
                                    />
                                ) : null}
                                {isLive && latestDeployment ? (
                                    <div className="grid gap-6 lg:grid-cols-2">
                                        {/* LEFT: LIVE STATUS OVERVIEW */}
                                        <section className="flex flex-col justify-between rounded-xl border bg-card p-6 shadow-2xs">
                                            <div>
                                                <div className="flex items-center justify-between gap-2">
                                                    <h2 className="flex items-center gap-2 text-base font-semibold">
                                                        <CheckCircle2 className="size-4 text-emerald-600 dark:text-emerald-400" />
                                                        Live Deployment
                                                    </h2>
                                                    <span className="rounded-full bg-emerald-500/15 px-2.5 py-0.5 text-xs font-medium text-emerald-700 dark:text-emerald-400">
                                                        Running
                                                    </span>
                                                </div>
                                                <dl className="mt-4 grid grid-cols-2 gap-y-2.5 text-xs">
                                                    <dt className="text-muted-foreground">
                                                        Release
                                                    </dt>
                                                    <dd className="font-medium">
                                                        {latestDeployment.commitMessage ??
                                                            latestDeployment.branch}
                                                    </dd>
                                                    <dt className="text-muted-foreground">
                                                        Deployed
                                                    </dt>
                                                    <dd>
                                                        {when(
                                                            latestDeployment.finishedAt ??
                                                                latestDeployment.createdAt,
                                                        )}
                                                    </dd>
                                                    <dt className="text-muted-foreground">
                                                        Server
                                                    </dt>
                                                    <dd>
                                                        <Link
                                                            href={`/servers/${app.server.ulid}`}
                                                            className="font-medium text-primary hover:underline"
                                                        >
                                                            {app.server.name}
                                                        </Link>
                                                    </dd>
                                                    <dt className="text-muted-foreground">
                                                        Build duration
                                                    </dt>
                                                    <dd className="tabular-nums">
                                                        {duration(
                                                            latestDeployment,
                                                        )}
                                                    </dd>
                                                </dl>
                                            </div>

                                            <div className="mt-5 flex flex-wrap items-center justify-between gap-3 border-t pt-4">
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setShowCompletedLog(
                                                            (v) => !v,
                                                        )
                                                    }
                                                    className="inline-flex items-center gap-1 text-xs font-medium text-muted-foreground hover:text-foreground"
                                                >
                                                    <ChevronRight
                                                        className={`size-3.5 transition-transform ${showCompletedLog ? 'rotate-90' : ''}`}
                                                    />
                                                    {showCompletedLog
                                                        ? 'Hide deploy log'
                                                        : 'View last deploy log'}
                                                </button>
                                                {app.url ? (
                                                    <a
                                                        href={app.url}
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        className="inline-flex items-center gap-1 text-xs font-medium text-primary hover:underline"
                                                    >
                                                        Visit Live Site
                                                        <ExternalLink className="size-3" />
                                                    </a>
                                                ) : null}
                                            </div>
                                        </section>

                                        {/* RIGHT: CORE & IMAGE UPDATES */}
                                        <section className="flex flex-col justify-between rounded-xl border bg-card p-6 shadow-2xs">
                                            <div>
                                                <div className="flex items-center justify-between gap-2">
                                                    <h2 className="flex items-center gap-2 text-base font-semibold">
                                                        <Sparkles className="size-4 text-primary" />
                                                        Core &amp; Image Updates
                                                    </h2>
                                                    {updateInfo ? (
                                                        <span
                                                            className={`rounded-full px-2.5 py-0.5 text-xs font-medium ${
                                                                updateInfo.updateAvailable
                                                                    ? 'bg-amber-500/15 text-amber-700 dark:text-amber-400'
                                                                    : 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-400'
                                                            }`}
                                                        >
                                                            {updateInfo.updateAvailable
                                                                ? 'Update Available'
                                                                : 'Up to Date'}
                                                        </span>
                                                    ) : null}
                                                </div>

                                                <p className="mt-2 text-xs leading-relaxed text-muted-foreground">
                                                    {updateError ? (
                                                        <span className="text-destructive">
                                                            {updateError}
                                                        </span>
                                                    ) : checkingUpdates &&
                                                      !updateInfo ? (
                                                        `Checking ${app.server.name} for container image and core updates…`
                                                    ) : updateInfo ? (
                                                        updateInfo.summary
                                                    ) : (
                                                        'Check for upstream Docker image digests, template versions, or new Git commits.'
                                                    )}
                                                </p>

                                                {updateInfo &&
                                                updateInfo.images.length > 0 ? (
                                                    <ul className="mt-4 divide-y rounded-lg border bg-muted/20 text-xs">
                                                        {updateInfo.images.map(
                                                            (img) => (
                                                                <li
                                                                    key={
                                                                        img.container
                                                                    }
                                                                    className="flex items-center justify-between gap-2 px-3 py-2"
                                                                >
                                                                    <div className="min-w-0">
                                                                        <div className="truncate font-mono font-medium">
                                                                            {
                                                                                img.image
                                                                            }
                                                                        </div>
                                                                        <div className="truncate text-[11px] text-muted-foreground">
                                                                            {
                                                                                img.container
                                                                            }
                                                                        </div>
                                                                    </div>
                                                                    <span
                                                                        className={`shrink-0 font-medium ${
                                                                            img.hasUpdate
                                                                                ? 'text-amber-600 dark:text-amber-400'
                                                                                : 'text-emerald-600 dark:text-emerald-400'
                                                                        }`}
                                                                    >
                                                                        {img.hasUpdate
                                                                            ? 'New digest'
                                                                            : 'Latest'}
                                                                    </span>
                                                                </li>
                                                            ),
                                                        )}
                                                    </ul>
                                                ) : null}
                                            </div>

                                            <div className="mt-5 flex flex-wrap items-center gap-2 border-t pt-4">
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="outline"
                                                    disabled={checkingUpdates}
                                                    onClick={() =>
                                                        void checkForUpdates()
                                                    }
                                                >
                                                    <RefreshCw
                                                        className={`mr-1.5 size-3.5 ${checkingUpdates ? 'animate-spin' : ''}`}
                                                    />
                                                    {checkingUpdates
                                                        ? 'Checking…'
                                                        : 'Check for Updates'}
                                                </Button>
                                                {can.deploy &&
                                                (app.composeProject !== null ||
                                                    updateInfo?.updateAvailable) ? (
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant={
                                                            updateInfo?.updateAvailable
                                                                ? 'default'
                                                                : 'outline'
                                                        }
                                                        disabled={
                                                            applyingUpdates
                                                        }
                                                        onClick={applyUpdates}
                                                    >
                                                        <Download className="mr-1.5 size-3.5" />
                                                        {applyingUpdates
                                                            ? 'Pulling & Updating…'
                                                            : app.composeProject
                                                              ? 'Pull Image Updates'
                                                              : 'Deploy Latest'}
                                                    </Button>
                                                ) : null}
                                            </div>
                                        </section>
                                    </div>
                                ) : null}

                                {app.type === 'laravel' ||
                                app.detectedType === 'laravel' ? (
                                    <LaravelStackCard
                                        app={app}
                                        isLive={isLive}
                                        canUpdate={can.update}
                                    />
                                ) : null}

                                {app.adminLogin ? (
                                    <AdminLoginCard login={app.adminLogin} />
                                ) : null}

                                {app.database ? (
                                    <section className="rounded-xl border bg-card p-6 shadow-2xs">
                                        <div className="flex flex-wrap items-center justify-between gap-3">
                                            <div>
                                                <h2 className="flex items-center gap-2 text-base font-semibold">
                                                    <Database className="size-4 text-primary" />
                                                    Database Credentials
                                                </h2>
                                                <p className="mt-0.5 text-xs text-muted-foreground">
                                                    Use these values in your
                                                    app&apos;s setup wizard or{' '}
                                                    <code className="font-mono">
                                                        .env
                                                    </code>{' '}
                                                    configuration.
                                                </p>
                                            </div>
                                            {app.database.connection ? (
                                                <span className="rounded-md border bg-muted/40 px-2.5 py-0.5 font-mono text-xs font-medium uppercase">
                                                    {app.database.connection}
                                                </span>
                                            ) : null}
                                        </div>

                                        <div className="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
                                            {(
                                                [
                                                    ['Host', app.database.host],
                                                    ['Port', app.database.port],
                                                    [
                                                        'Database',
                                                        app.database.database,
                                                    ],
                                                    [
                                                        'Username',
                                                        app.database.username,
                                                    ],
                                                    [
                                                        'Password',
                                                        app.database.password,
                                                    ],
                                                ] as const
                                            ).map(([label, val]) =>
                                                val ? (
                                                    <div
                                                        key={label}
                                                        className="rounded-lg border bg-muted/30 px-3 py-2"
                                                    >
                                                        <div className="text-[11px] font-medium text-muted-foreground">
                                                            {label}
                                                        </div>
                                                        <div className="mt-1 flex items-center justify-between gap-1.5">
                                                            <code className="min-w-0 truncate font-mono text-xs font-semibold">
                                                                {val}
                                                            </code>
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    copyDb(val)
                                                                }
                                                                aria-label={`Copy ${label}`}
                                                                className="shrink-0 rounded p-0.5 text-primary hover:bg-primary/10"
                                                            >
                                                                {copiedDb ===
                                                                val ? (
                                                                    <Check className="size-3.5 text-live" />
                                                                ) : (
                                                                    <Copy className="size-3.5" />
                                                                )}
                                                            </button>
                                                        </div>
                                                    </div>
                                                ) : null,
                                            )}
                                        </div>
                                    </section>
                                ) : null}

                                {(!isLive || showCompletedLog) &&
                                latestDeployment ? (
                                    <section
                                        aria-labelledby="latest"
                                        className="flex flex-col gap-4 rounded-xl border bg-card p-6 shadow-2xs"
                                    >
                                        <div className="flex flex-wrap items-baseline justify-between gap-2">
                                            <h2
                                                id="latest"
                                                className="text-base font-semibold"
                                            >
                                                {latestDeployment.commitMessage ??
                                                    'Latest deploy'}
                                            </h2>
                                            <span className="text-xs text-muted-foreground">
                                                {
                                                    triggerLabel[
                                                        latestDeployment.trigger
                                                    ]
                                                }
                                                {latestDeployment.by
                                                    ? ` by ${latestDeployment.by}`
                                                    : ''}
                                                {latestDeployment.commitSha ? (
                                                    <span className="ml-2 font-mono">
                                                        {latestDeployment.commitSha.slice(
                                                            0,
                                                            7,
                                                        )}
                                                    </span>
                                                ) : null}
                                            </span>
                                        </div>
                                        {latestDeployment.status === 'failed' &&
                                        latestDeployment.failureReason ? (
                                            <div
                                                role="alert"
                                                className="rounded-lg border border-halt/40 bg-halt/5 p-4"
                                            >
                                                <p className="font-medium text-halt">
                                                    Deploy failed
                                                </p>
                                                <p className="mt-1 text-sm">
                                                    {
                                                        latestDeployment.failureReason
                                                    }
                                                </p>
                                                {can.deploy &&
                                                latestDeployment.boostRetry ? (
                                                    <BoostRetryActions
                                                        app={app}
                                                        deploymentUlid={
                                                            latestDeployment.ulid
                                                        }
                                                        retry={
                                                            latestDeployment.boostRetry
                                                        }
                                                        canUpdate={can.update}
                                                        error={errors.boost}
                                                    />
                                                ) : null}
                                            </div>
                                        ) : null}
                                        {latestDeployment.status ===
                                        'queued' ? (
                                            <p className="text-sm text-muted-foreground">
                                                Waiting to start…
                                            </p>
                                        ) : null}
                                        <DeploymentLog
                                            key={latestDeployment.ulid}
                                            stages={latestDeployment.stages}
                                            live={live}
                                            downloadHref={`/apps/${app.ulid}/deployments/${latestDeployment.ulid}/log`}
                                        />
                                    </section>
                                ) : !latestDeployment ? (
                                    <section className="rounded-xl border border-dashed p-6">
                                        <p className="font-medium">
                                            Not deployed yet
                                        </p>
                                        <p className="mt-1 text-sm text-muted-foreground">
                                            {app.repositoryProvider === 'git'
                                                ? 'If the repository is private, add the deploy key from Settings to it first. Then deploy.'
                                                : 'Set any environment variables first if the app needs them, then deploy.'}
                                        </p>
                                    </section>
                                ) : null}

                                <AiDeploymentAssistant
                                    appUlid={app.ulid}
                                    appName={app.name}
                                    deploymentUlid={latestDeployment?.ulid ?? null}
                                    hasFailedDeployment={
                                        latestDeployment?.status === 'failed'
                                    }
                                    available={aiAssistantAvailable}
                                />

                                <DeploymentsTable
                                    appUlid={app.ulid}
                                    deployments={deployments}
                                    canDeploy={can.deploy}
                                    isTemplate={app.template !== null}
                                />
                            </div>
                        ) : null}

                        {/* RUNTIME & CONTAINERS TAB */}
                        {tab === 'runtime' ? (
                            <div className="flex flex-col gap-6">
                                <section className="rounded-xl border bg-card p-6 shadow-2xs">
                                    <div className="flex flex-wrap items-center justify-between gap-4">
                                        <div>
                                            <h2 className="flex items-center gap-2 text-base font-semibold">
                                                <Box className="size-4 text-primary" />
                                                Runtime Controls &amp;
                                                Containers
                                            </h2>
                                            <p className="mt-1 text-xs text-muted-foreground">
                                                {usesDocker
                                                    ? `Docker Compose project "${app.composeProject}" on ${app.server.name}.`
                                                    : `Native runtime at ${app.appPath} on ${app.server.name}.`}
                                                {diskUsage
                                                    ? ` · Disk footprint: ${diskUsage}`
                                                    : ''}
                                            </p>
                                        </div>

                                        <div className="flex flex-wrap items-center gap-2">
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                disabled={containersLoading}
                                                onClick={() =>
                                                    void fetchContainers()
                                                }
                                            >
                                                <RefreshCw
                                                    className={`mr-1.5 size-3.5 ${containersLoading ? 'animate-spin' : ''}`}
                                                />
                                                Refresh
                                            </Button>
                                            {can.deploy ? (
                                                <>
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="outline"
                                                        onClick={() =>
                                                            powerAction(
                                                                'restart',
                                                            )
                                                        }
                                                    >
                                                        <RotateCw className="mr-1.5 size-3.5" />
                                                        Restart
                                                    </Button>
                                                    {usesDocker ? (
                                                        <>
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                variant="outline"
                                                                onClick={() =>
                                                                    powerAction(
                                                                        'start',
                                                                    )
                                                                }
                                                            >
                                                                <Play className="mr-1.5 size-3.5" />
                                                                Start
                                                            </Button>
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                variant="outline"
                                                                onClick={() =>
                                                                    powerAction(
                                                                        'stop',
                                                                    )
                                                                }
                                                            >
                                                                <Power className="mr-1.5 size-3.5" />
                                                                Stop
                                                            </Button>
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                onClick={() =>
                                                                    powerAction(
                                                                        'pull',
                                                                    )
                                                                }
                                                            >
                                                                <Download className="mr-1.5 size-3.5" />
                                                                Pull &amp;
                                                                Update Images
                                                            </Button>
                                                        </>
                                                    ) : null}
                                                </>
                                            ) : null}
                                        </div>
                                    </div>

                                    {containersError ? (
                                        <InputError
                                            message={containersError}
                                            className="mt-4"
                                        />
                                    ) : null}

                                    {usesDocker ? (
                                        containersLoading &&
                                        containers.length === 0 ? (
                                            <p className="mt-5 text-sm text-muted-foreground">
                                                Inspecting containers on{' '}
                                                {app.server.name}…
                                            </p>
                                        ) : containers.length === 0 ? (
                                            <p className="mt-5 text-sm text-muted-foreground">
                                                No containers found yet. Deploy
                                                or start the application to
                                                launch its containers.
                                            </p>
                                        ) : (
                                            <div className="mt-5 overflow-x-auto rounded-lg border">
                                                <table className="w-full text-left text-xs">
                                                    <thead className="border-b bg-muted/30 text-muted-foreground">
                                                        <tr>
                                                            <th className="px-4 py-2.5 font-medium">
                                                                Container
                                                            </th>
                                                            <th className="px-4 py-2.5 font-medium">
                                                                Image
                                                            </th>
                                                            <th className="px-4 py-2.5 font-medium">
                                                                State
                                                            </th>
                                                            <th className="px-4 py-2.5 font-medium">
                                                                Uptime / Status
                                                            </th>
                                                            <th className="px-4 py-2.5 font-medium">
                                                                Ports
                                                            </th>
                                                        </tr>
                                                    </thead>
                                                    <tbody className="divide-y">
                                                        {containers.map((c) => (
                                                            <tr key={c.id}>
                                                                <td className="px-4 py-3 font-mono font-medium">
                                                                    {c.name}
                                                                </td>
                                                                <td className="px-4 py-3 font-mono text-muted-foreground">
                                                                    {c.image}
                                                                </td>
                                                                <td className="px-4 py-3">
                                                                    <StatusDot
                                                                        status={
                                                                            c.state ===
                                                                            'running'
                                                                                ? 'ready'
                                                                                : c.state ===
                                                                                    'restarting'
                                                                                  ? 'running'
                                                                                  : 'offline'
                                                                        }
                                                                        label={
                                                                            c.state
                                                                        }
                                                                        className="text-xs capitalize"
                                                                    />
                                                                </td>
                                                                <td className="px-4 py-3 text-muted-foreground">
                                                                    {c.status}
                                                                </td>
                                                                <td className="px-4 py-3 font-mono text-muted-foreground">
                                                                    {c.ports ||
                                                                        '—'}
                                                                </td>
                                                            </tr>
                                                        ))}
                                                    </tbody>
                                                </table>
                                            </div>
                                        )
                                    ) : (
                                        <div className="mt-5 grid gap-4 sm:grid-cols-3">
                                            <div className="rounded-lg border p-4">
                                                <div className="text-xs text-muted-foreground">
                                                    Release Path
                                                </div>
                                                <div className="mt-1 font-mono text-xs font-medium">
                                                    {app.appPath}/current
                                                </div>
                                            </div>
                                            <div className="rounded-lg border p-4">
                                                <div className="text-xs text-muted-foreground">
                                                    Disk Usage
                                                </div>
                                                <div className="mt-1 font-mono text-sm font-semibold">
                                                    {diskUsage ?? '—'}
                                                </div>
                                            </div>
                                            <div className="rounded-lg border p-4">
                                                <div className="text-xs text-muted-foreground">
                                                    Upload Limit
                                                </div>
                                                <div className="mt-1 font-mono text-sm font-semibold uppercase">
                                                    {app.clientMaxBodySize}
                                                </div>
                                            </div>
                                        </div>
                                    )}
                                </section>
                            </div>
                        ) : null}

                        {/* RUNTIME LOGS TAB */}
                        {tab === 'logs' ? (
                            <div className="flex flex-col gap-4">
                                <div className="flex flex-wrap items-center justify-between gap-3">
                                    <div className="flex items-center gap-2">
                                        <select
                                            aria-label="Log source"
                                            value={logSource}
                                            onChange={(e) =>
                                                setLogSource(e.target.value)
                                            }
                                            className="h-9 rounded-md border border-input bg-card px-3 text-sm"
                                        >
                                            {LOG_SOURCES.map((ls) => (
                                                <option
                                                    key={ls.value}
                                                    value={ls.value}
                                                >
                                                    {ls.label}
                                                </option>
                                            ))}
                                        </select>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            disabled={logLoading}
                                            onClick={() =>
                                                void fetchLogs(logSource)
                                            }
                                        >
                                            <RefreshCw
                                                className={`mr-1.5 size-3.5 ${logLoading ? 'animate-spin' : ''}`}
                                            />
                                            Refresh
                                        </Button>
                                    </div>
                                </div>
                                {logError ? (
                                    <InputError message={logError} />
                                ) : (
                                    <TaskLog
                                        title={
                                            LOG_SOURCES.find(
                                                (l) => l.value === logSource,
                                            )?.label ?? 'Application logs'
                                        }
                                        output={
                                            logLoading && logContent === ''
                                                ? 'Loading logs…'
                                                : logContent || '(empty)'
                                        }
                                        live={false}
                                    />
                                )}
                            </div>
                        ) : null}

                        {/* CONSOLE TAB */}
                        {tab === 'console' ? (
                            <section className="flex flex-col gap-4 rounded-xl border bg-card p-6 shadow-2xs">
                                <div>
                                    <h2 className="flex items-center gap-2 text-base font-semibold">
                                        <Terminal className="size-4 text-primary" />
                                        Application Console
                                    </h2>
                                    <p className="mt-1 text-xs text-muted-foreground">
                                        {app.composeProject
                                            ? `Executes commands inside the primary container of ${app.composeProject} on ${app.server.name}.`
                                            : `Executes commands as user "upentra" inside ${app.appPath}/current on ${app.server.name}.`}
                                    </p>
                                </div>

                                {can.update ? (
                                    <>
                                        <div className="flex flex-wrap gap-1.5">
                                            {consolePresets.map((p) => (
                                                <Button
                                                    key={p.label}
                                                    type="button"
                                                    size="sm"
                                                    variant="outline"
                                                    className="h-7 text-xs"
                                                    disabled={consoleRunning}
                                                    onClick={() => {
                                                        setConsoleCmd(p.cmd);
                                                        void runConsole(p.cmd);
                                                    }}
                                                >
                                                    {p.label}
                                                </Button>
                                            ))}
                                        </div>

                                        <pre className="h-72 overflow-auto rounded-lg border bg-[#0d1117] p-4 font-mono text-xs text-slate-200">
                                            {consoleOut ||
                                                `# Connected to ${app.name} on ${app.server.name}.\n# Click a preset above or run a command below.\n`}
                                        </pre>

                                        <form
                                            onSubmit={(e) => {
                                                e.preventDefault();
                                                void runConsole();
                                            }}
                                            className="flex gap-2"
                                        >
                                            <Input
                                                value={consoleCmd}
                                                onChange={(e) =>
                                                    setConsoleCmd(
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder="Enter command..."
                                                className="font-mono text-xs"
                                                disabled={consoleRunning}
                                            />
                                            <Button
                                                type="submit"
                                                disabled={consoleRunning}
                                            >
                                                {consoleRunning
                                                    ? 'Running…'
                                                    : 'Run'}
                                            </Button>
                                        </form>
                                    </>
                                ) : (
                                    <p className="text-sm text-muted-foreground">
                                        You need update permissions on this app
                                        to run console commands.
                                    </p>
                                )}
                            </section>
                        ) : null}

                        {/* ENVIRONMENT TAB */}
                        {tab === 'environment' ? (
                            <div className="flex flex-col gap-4">
                                {can.update &&
                                app.template === null &&
                                !app.database ? (
                                    <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border bg-muted/30 p-4">
                                        <div className="text-xs">
                                            <div className="font-semibold text-foreground">
                                                Need a database for {app.name}?
                                            </div>
                                            <div className="text-muted-foreground">
                                                Auto-create a MySQL database and
                                                user on {app.server.name} and
                                                inject{' '}
                                                <code className="font-mono">
                                                    DB_*
                                                </code>{' '}
                                                +{' '}
                                                <code className="font-mono">
                                                    DATABASE_URL
                                                </code>{' '}
                                                automatically.
                                            </div>
                                        </div>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            disabled={autoDbLoading}
                                            onClick={() => {
                                                setAutoDbLoading(true);
                                                router.post(
                                                    `/apps/${app.ulid}/auto-database`,
                                                    {},
                                                    {
                                                        preserveScroll: true,
                                                        onFinish: () =>
                                                            setAutoDbLoading(
                                                                false,
                                                            ),
                                                    },
                                                );
                                            }}
                                        >
                                            <Database className="mr-1.5 size-3.5" />
                                            {autoDbLoading
                                                ? 'Provisioning…'
                                                : 'Auto-Provision Database'}
                                        </Button>
                                    </div>
                                ) : null}
                                <EnvEditor
                                    appUlid={app.ulid}
                                    variables={environment}
                                    canEdit={can.update}
                                />
                            </div>
                        ) : null}

                        {/* DOMAINS TAB */}
                        {tab === 'domains' ? (
                            <DomainsPanel
                                appUlid={app.ulid}
                                domains={domains}
                                serverIp={app.serverIp}
                                canManage={can.manageDomains}
                                previewUrl={app.previewUrl}
                                quota={domainQuota}
                            />
                        ) : null}

                        {/* CRON TAB */}
                        {tab === 'cron' ? (
                            cron ? (
                                <div className="flex flex-col gap-3">
                                    <p className="text-sm text-muted-foreground">
                                        Scheduled tasks for {app.name}. They run
                                        on{' '}
                                        <Link
                                            href={`/servers/${cron.serverUlid}?tab=cron`}
                                            className="underline underline-offset-2"
                                        >
                                            {cron.serverName}
                                        </Link>{' '}
                                        as the upentra user, with the
                                        server&apos;s other cron jobs.
                                    </p>
                                    <CronPanel
                                        serverUlid={cron.serverUlid}
                                        jobs={cron.jobs}
                                        presets={cron.presets}
                                        laravelApps={cron.laravelApps}
                                        outOfSync={cron.outOfSync}
                                        canManage={cron.canManage}
                                        lockedApp={cron.app}
                                        emptyText="No cron jobs for this app yet."
                                    />
                                </div>
                            ) : (
                                <p className="text-sm text-muted-foreground">
                                    This app isn&apos;t on a server yet.
                                </p>
                            )
                        ) : null}

                        {/* SECURITY TAB (WordPress and WooCommerce apps only) */}
                        {tab === 'security' && app.wordpress ? (
                            <SecurityPanel appUlid={app.ulid} />
                        ) : null}

                        {/* SETTINGS TAB */}
                        {tab === 'settings' ? (
                            <SettingsPanel
                                app={app}
                                types={types}
                                buildBoost={buildBoost}
                                canUpdate={can.update}
                                canDelete={can.delete}
                            />
                        ) : null}
                    </div>
                </div>
            </div>

            {can.create && cloneServers.length > 0 ? (
                <CloneSiteDialog
                    open={cloneOpen}
                    onOpenChange={setCloneOpen}
                    appUlid={app.ulid}
                    appName={app.name}
                    currentServerUlid={app.server.ulid}
                    servers={cloneServers}
                />
            ) : null}

            {can.update && app.template === null ? (
                <RepositoryDialog
                    app={app}
                    open={repositoryOpen}
                    onOpenChange={setRepositoryOpen}
                />
            ) : null}
        </>
    );
}

function DeploymentsTable({
    appUlid,
    deployments,
    canDeploy,
    isTemplate,
}: {
    appUlid: string;
    deployments: DeploymentSummary[];
    canDeploy: boolean;
    isTemplate: boolean;
}) {
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const liveUlid = deployments.find((d) => d.status === 'completed')?.ulid;

    if (deployments.length === 0) {
        return (
            <p className="text-muted-foreground">
                Deploys show up here, newest first.
            </p>
        );
    }

    return (
        <div className="flex flex-col gap-2">
            <InputError message={errors.deployment} />
            <div className="overflow-x-auto rounded-xl border bg-card shadow-2xs">
                <table className="w-full min-w-[760px] text-left text-sm">
                    <thead className="border-b bg-muted/30 text-xs text-muted-foreground">
                        <tr>
                            <th className="px-4 py-3 font-medium">Release</th>
                            <th className="px-4 py-3 font-medium">Status</th>
                            <th className="px-4 py-3 font-medium">Started</th>
                            <th className="px-4 py-3 font-medium">Took</th>
                            <th className="px-4 py-3 font-medium">
                                <span className="sr-only">Actions</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody className="divide-y">
                        {deployments.map((d) => (
                            <tr key={d.ulid}>
                                <td className="max-w-[22rem] px-4 py-3">
                                    <div className="truncate font-medium">
                                        {d.commitMessage ?? d.branch}
                                    </div>
                                    <div className="text-xs text-muted-foreground">
                                        {d.commitSha ? (
                                            <span className="font-mono">
                                                {d.commitSha.slice(0, 7)}
                                            </span>
                                        ) : null}{' '}
                                        {triggerLabel[d.trigger]}
                                        {d.by ? ` by ${d.by}` : ''}
                                    </div>
                                    {d.buildBoost ? (
                                        <div className="text-xs text-muted-foreground">
                                            {boostLine(d.buildBoost)}
                                        </div>
                                    ) : null}
                                </td>
                                <td className="px-4 py-3">
                                    <DeploymentStatusDot
                                        status={d.status}
                                        live={d.ulid === liveUlid}
                                    />
                                </td>
                                <td className="px-4 py-3 text-xs text-muted-foreground">
                                    {when(d.createdAt)}
                                </td>
                                <td className="px-4 py-3 text-xs text-muted-foreground tabular-nums">
                                    {duration(d)}
                                </td>
                                <td className="px-4 py-3 text-right">
                                    {canDeploy ? (
                                        <div className="flex justify-end gap-1">
                                            {d.canRollback ? (
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    onClick={() => {
                                                        if (
                                                            confirm(
                                                                `Roll back to ${d.commitSha?.slice(0, 7) ?? 'this deploy'}? It goes live again after a health check.`,
                                                            )
                                                        ) {
                                                            router.post(
                                                                `/apps/${appUlid}/deployments/${d.ulid}/rollback`,
                                                                {},
                                                                {
                                                                    preserveScroll: true,
                                                                },
                                                            );
                                                        }
                                                    }}
                                                >
                                                    Roll back
                                                </Button>
                                            ) : null}
                                            {d.commitSha || isTemplate ? (
                                                <Button
                                                    size="sm"
                                                    variant="ghost"
                                                    onClick={() =>
                                                        router.post(
                                                            `/apps/${appUlid}/deployments/${d.ulid}/redeploy`,
                                                            {},
                                                            {
                                                                preserveScroll: true,
                                                            },
                                                        )
                                                    }
                                                >
                                                    Redeploy
                                                </Button>
                                            ) : null}
                                        </div>
                                    ) : null}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </div>
    );
}

function SettingsPanel({
    app,
    types,
    buildBoost,
    canUpdate,
    canDelete,
}: {
    app: AppDetail;
    types: Option[];
    buildBoost: AppBuildBoost | null;
    canUpdate: boolean;
    canDelete: boolean;
}) {
    const [copied, copy] = useClipboard();
    const [repositoryOpen, setRepositoryOpen] = useState(false);

    const form = useForm({
        name: app.name,
        auto_deploy: app.autoDeploy,
        type: app.type,
        web_directory: app.webDirectory ?? '',
        health_check_path: app.healthCheckPath,
        deploy_script: app.deployScript ?? '',
        build_command: app.buildCommand ?? '',
        start_command: app.startCommand ?? '',
        build_with: app.buildWith ?? 'toolchain',
        dockerfile_path: app.dockerfilePath ?? '',
        container_port: app.containerPort ?? '',
        build_boost: buildBoost?.setting ?? '',
        php_version: app.phpVersion ?? '',
        php_memory_limit: app.phpMemoryLimit ?? '',
        client_max_body_size: app.clientMaxBodySize || '64m',
        proxy_read_timeout: app.proxyReadTimeout || 300,
        force_https: app.forceHttps,
        security_headers: app.securityHeaders,
        maintenance_mode: app.maintenanceMode,
        basic_auth_enabled: app.basicAuthEnabled,
        basic_auth_user: app.basicAuthUser ?? '',
        basic_auth_password: '',
    });
    const remove = useForm({ confirm: '' });

    const save = (event: FormEvent) => {
        event.preventDefault();
        form.patch(`/apps/${app.ulid}`, {
            preserveScroll: true,
            onSuccess: () => form.setData('basic_auth_password', ''),
        });
    };

    return (
        <div className="flex max-w-4xl flex-col gap-6">
            <form onSubmit={save} className="flex flex-col gap-6">
                {/* 1. GENERAL & SERVER PATHS */}
                <section className="rounded-xl border bg-card p-6 shadow-2xs">
                    <h3 className="flex items-center gap-2 text-base font-semibold">
                        <HardDrive className="size-4 text-primary" />
                        General &amp; Deployment Paths
                    </h3>
                    <p className="mt-1 text-xs text-muted-foreground">
                        Application display name and server filesystem metadata
                        on {app.server.name}.
                    </p>

                    <div className="mt-5 grid gap-4 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label htmlFor="settings-name">
                                Application Name
                            </Label>
                            <Input
                                id="settings-name"
                                value={form.data.name}
                                onChange={(e) =>
                                    form.setData('name', e.target.value)
                                }
                                disabled={!canUpdate}
                                maxLength={50}
                            />
                            <InputError message={form.errors.name} />
                        </div>

                        <div className="grid gap-2">
                            <Label>Server Directory</Label>
                            <div className="flex items-center gap-2 rounded-md border bg-muted/40 px-3 py-2">
                                <code className="min-w-0 flex-1 truncate font-mono text-xs">
                                    {app.appPath}
                                </code>
                                <button
                                    type="button"
                                    onClick={() => copy(app.appPath)}
                                    className="text-primary hover:opacity-80"
                                    aria-label="Copy app directory"
                                >
                                    {copied === app.appPath ? (
                                        <Check className="size-3.5 text-live" />
                                    ) : (
                                        <Copy className="size-3.5" />
                                    )}
                                </button>
                            </div>
                        </div>

                        {app.composeProject ? (
                            <div className="grid gap-2">
                                <Label>Docker Compose Project</Label>
                                <div className="flex items-center gap-2 rounded-md border bg-muted/40 px-3 py-2">
                                    <code className="min-w-0 flex-1 truncate font-mono text-xs">
                                        {app.composeProject}
                                    </code>
                                    <button
                                        type="button"
                                        onClick={() =>
                                            copy(app.composeProject ?? '')
                                        }
                                        className="text-primary hover:opacity-80"
                                        aria-label="Copy compose project"
                                    >
                                        {copied === app.composeProject ? (
                                            <Check className="size-3.5 text-live" />
                                        ) : (
                                            <Copy className="size-3.5" />
                                        )}
                                    </button>
                                </div>
                            </div>
                        ) : null}

                        {app.template ? (
                            <div className="grid gap-2">
                                <Label>Installed Template</Label>
                                <div className="flex items-center gap-2">
                                    <div className="flex h-9 flex-1 items-center rounded-md border bg-muted/40 px-3 text-xs font-medium">
                                        {app.template.name}{' '}
                                        {app.template.version}
                                    </div>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={() =>
                                            router.post(
                                                `/apps/${app.ulid}/template/reapply`,
                                                {},
                                                {
                                                    preserveScroll: true,
                                                    onBefore: () =>
                                                        window.confirm(
                                                            `Re-render ${app.name}'s compose from the current template and redeploy? Data volumes and your settings are kept.`,
                                                        ),
                                                },
                                            )
                                        }
                                    >
                                        Re-apply template
                                    </Button>
                                </div>
                            </div>
                        ) : null}
                    </div>
                </section>

                {(app.phpSupported ||
                    app.phpVersions.length > 0 ||
                    app.phpVersion ||
                    app.phpMemoryLimit) && (
                    <section className="rounded-xl border bg-card p-6 shadow-2xs">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h3 className="text-base font-semibold">
                                PHP runtime
                            </h3>
                            {app.phpMode === 'native' ? (
                                <span className="rounded-full border bg-muted/50 px-2.5 py-0.5 text-[11px] font-medium text-muted-foreground">
                                    Native PHP-FPM · {app.server.name}
                                </span>
                            ) : (
                                <span className="rounded-full border bg-muted/50 px-2.5 py-0.5 text-[11px] font-medium text-muted-foreground">
                                    Container PHP runtime
                                </span>
                            )}
                        </div>
                        <p className="mt-1 text-xs text-muted-foreground">
                            {app.phpMode === 'native'
                                ? `Binds Nginx PHP-FPM, Composer, Artisan, queue workers, and scheduled jobs to the selected PHP version. Nginx reloads immediately on ${app.server.name}; redeploy to rebuild with the new CLI version.`
                                : 'Deploy this site to apply saved PHP settings. When you select an override, PHP also uses the upload limit and timeout below.'}
                        </p>
                        <div className="mt-5 grid gap-5 sm:grid-cols-2">
                            {app.phpVersions.length > 0 || app.phpVersion ? (
                                <div className="grid gap-2">
                                    <Label htmlFor="php_version">
                                        PHP version
                                    </Label>
                                    <select
                                        id="php_version"
                                        value={form.data.php_version}
                                        disabled={!canUpdate}
                                        className="h-9 rounded-md border border-input bg-background px-3 text-sm"
                                        onChange={(event) =>
                                            form.setData(
                                                'php_version',
                                                event.target.value,
                                            )
                                        }
                                    >
                                        <option value="">
                                            {app.phpMode === 'native'
                                                ? 'Server default (PHP 8.4)'
                                                : 'Template default'}
                                        </option>
                                        {app.phpVersions.map((value) => {
                                            const installed =
                                                app.phpMode === 'native' &&
                                                (
                                                    app.installedPhpVersions ??
                                                    []
                                                ).includes(value);
                                            return (
                                                <option
                                                    key={value}
                                                    value={value}
                                                >
                                                    PHP {value}
                                                    {installed
                                                        ? ' (installed)'
                                                        : ''}
                                                </option>
                                            );
                                        })}
                                    </select>
                                    <InputError
                                        message={form.errors.php_version}
                                    />
                                </div>
                            ) : (
                                <div className="grid gap-2">
                                    <Label>PHP version</Label>
                                    <div className="flex h-9 items-center rounded-md border border-input bg-muted/40 px-3 text-sm text-muted-foreground">
                                        Managed by container image
                                    </div>
                                </div>
                            )}

                            <div className="grid gap-2">
                                <Label htmlFor="php_memory_limit">
                                    Memory limit per request
                                </Label>
                                <select
                                    id="php_memory_limit"
                                    value={form.data.php_memory_limit}
                                    disabled={!canUpdate}
                                    className="h-9 rounded-md border border-input bg-background px-3 text-sm"
                                    onChange={(event) =>
                                        form.setData(
                                            'php_memory_limit',
                                            event.target.value,
                                        )
                                    }
                                >
                                    <option value="">
                                        {app.phpMode === 'native'
                                            ? 'Server default'
                                            : 'Template default'}
                                    </option>
                                    {app.phpMemoryLimits.map((value) => (
                                        <option key={value} value={value}>
                                            {value}
                                        </option>
                                    ))}
                                </select>
                                <InputError
                                    message={form.errors.php_memory_limit}
                                />
                            </div>
                        </div>
                    </section>
                )}
                {/* 2. WEB SERVER, UPLOAD LIMITS & BUILD SETTINGS */}
                <section className="rounded-xl border bg-card p-6 shadow-2xs">
                    <h3 className="flex items-center gap-2 text-base font-semibold">
                        <Globe className="size-4 text-primary" />
                        Web Server, Upload Limits &amp; Health Check
                    </h3>
                    <p className="mt-1 text-xs text-muted-foreground">
                        Nginx upload limits and request timeouts apply
                        immediately on {app.server.name} when saved.
                    </p>

                    <div className="mt-5 grid gap-5 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label htmlFor="settings-body-size">
                                Max Upload / Body Size
                            </Label>
                            <select
                                id="settings-body-size"
                                value={form.data.client_max_body_size}
                                onChange={(e) =>
                                    form.setData(
                                        'client_max_body_size',
                                        e.target.value,
                                    )
                                }
                                disabled={!canUpdate}
                                className="h-9 rounded-md border border-input bg-background px-3 text-sm"
                            >
                                {UPLOAD_SIZES.map((s) => (
                                    <option key={s.value} value={s.value}>
                                        {s.label}
                                    </option>
                                ))}
                            </select>
                            <p className="text-xs text-muted-foreground">
                                Increase to 128 MB+ for large WordPress themes,
                                plugins, or media uploads.
                            </p>
                            <InputError
                                message={form.errors.client_max_body_size}
                            />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="settings-timeout">
                                Request / Proxy Timeout (seconds)
                            </Label>
                            <Input
                                id="settings-timeout"
                                type="number"
                                min={30}
                                max={900}
                                value={form.data.proxy_read_timeout}
                                onChange={(e) =>
                                    form.setData(
                                        'proxy_read_timeout',
                                        Number(e.target.value) || 300,
                                    )
                                }
                                disabled={!canUpdate}
                                className="font-mono text-sm"
                            />
                            <p className="text-xs text-muted-foreground">
                                How long Nginx waits for long imports or slow
                                upstream responses (30–900s).
                            </p>
                            <InputError
                                message={form.errors.proxy_read_timeout}
                            />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="settings-health">
                                Health Check Path
                            </Label>
                            <Input
                                id="settings-health"
                                value={form.data.health_check_path}
                                onChange={(e) =>
                                    form.setData(
                                        'health_check_path',
                                        e.target.value,
                                    )
                                }
                                disabled={!canUpdate}
                                className="font-mono text-sm"
                                spellCheck={false}
                            />
                            <p className="text-xs text-muted-foreground">
                                Each release must answer here with HTTP 2xx or
                                3xx before receiving traffic.
                            </p>
                            <InputError
                                message={form.errors.health_check_path}
                            />
                        </div>

                        {app.template === null ? (
                            <>
                                <div className="grid gap-2 sm:col-span-2">
                                    <Label>Git Repository</Label>
                                    <div className="flex flex-wrap items-center justify-between gap-3 rounded-md border bg-muted/40 px-3 py-2">
                                        <div className="min-w-0 text-sm">
                                            <p className="truncate font-mono">
                                                {app.repositoryUrl}
                                            </p>
                                            <p className="text-xs text-muted-foreground">
                                                Branch{' '}
                                                <span className="font-mono text-foreground">
                                                    {app.branch}
                                                </span>
                                                {app.hasRepositoryToken
                                                    ? ' · Access token saved'
                                                    : ''}
                                            </p>
                                        </div>
                                        {canUpdate ? (
                                            <Button
                                                type="button"
                                                variant="outline"
                                                size="sm"
                                                onClick={() =>
                                                    setRepositoryOpen(true)
                                                }
                                            >
                                                <Pencil className="size-3.5" />
                                                Change repository
                                            </Button>
                                        ) : null}
                                    </div>
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="settings-type">
                                        Framework / Runtime
                                    </Label>
                                    <select
                                        id="settings-type"
                                        value={form.data.type}
                                        onChange={(e) =>
                                            form.setData('type', e.target.value)
                                        }
                                        disabled={!canUpdate}
                                        className="h-9 rounded-md border border-input bg-background px-3 text-sm"
                                    >
                                        {types.map((t) => (
                                            <option
                                                key={t.value}
                                                value={t.value}
                                            >
                                                {t.label}
                                            </option>
                                        ))}
                                    </select>
                                    <InputError message={form.errors.type} />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="settings-webdir">
                                        Web Root Directory (optional)
                                    </Label>
                                    <Input
                                        id="settings-webdir"
                                        value={form.data.web_directory}
                                        onChange={(e) =>
                                            form.setData(
                                                'web_directory',
                                                e.target.value,
                                            )
                                        }
                                        disabled={!canUpdate}
                                        placeholder="public"
                                        className="font-mono text-sm"
                                        spellCheck={false}
                                    />
                                    <InputError
                                        message={form.errors.web_directory}
                                    />
                                </div>

                                <div className="flex items-start gap-2.5 sm:col-span-2">
                                    <Checkbox
                                        id="settings-auto"
                                        checked={form.data.auto_deploy}
                                        onCheckedChange={(checked) =>
                                            form.setData(
                                                'auto_deploy',
                                                checked === true,
                                            )
                                        }
                                        disabled={!canUpdate}
                                    />
                                    <div className="grid gap-1">
                                        <Label htmlFor="settings-auto">
                                            Deploy automatically on every Git
                                            push
                                        </Label>
                                        <p className="text-xs text-muted-foreground">
                                            {form.data.auto_deploy
                                                ? `Automatic: every push to ${app.branch} starts a new release.`
                                                : `Manual: a push to ${app.branch} shows up on this page and deploys only when you click Deploy now or Redeploy.`}
                                        </p>
                                    </div>
                                </div>

                                <div className="grid gap-2 sm:col-span-2">
                                    <Label htmlFor="settings-build-command">
                                        Build Command (optional)
                                    </Label>
                                    <Input
                                        id="settings-build-command"
                                        value={form.data.build_command}
                                        onChange={(e) =>
                                            form.setData(
                                                'build_command',
                                                e.target.value,
                                            )
                                        }
                                        disabled={!canUpdate}
                                        placeholder="pnpm run build"
                                        className="font-mono text-sm"
                                        spellCheck={false}
                                    />
                                    <p className="text-xs text-muted-foreground">
                                        Runs in the release folder instead of
                                        the package.json build script, with
                                        node_modules/.bin on the PATH. For a
                                        monorepo on a small server, build one
                                        package at a time, e.g.{' '}
                                        <code>
                                            turbo run build --concurrency=1
                                        </code>
                                        .
                                    </p>
                                    <InputError
                                        message={form.errors.build_command}
                                    />
                                </div>

                                <div className="grid gap-2 sm:col-span-2">
                                    <Label htmlFor="settings-start-command">
                                        Start Command (optional)
                                    </Label>
                                    <Input
                                        id="settings-start-command"
                                        value={form.data.start_command}
                                        onChange={(e) =>
                                            form.setData(
                                                'start_command',
                                                e.target.value,
                                            )
                                        }
                                        disabled={!canUpdate}
                                        placeholder={
                                            form.data.type === 'rust' ||
                                            form.data.type === 'go'
                                                ? './.upentra/bin/server --http'
                                                : 'node dist/server.js'
                                        }
                                        className="font-mono text-sm"
                                        spellCheck={false}
                                    />
                                    <p className="text-xs text-muted-foreground">
                                        Node.js, Next.js, and Rust or Go apps
                                        built on the server run under pm2 in
                                        the release folder and must listen on{' '}
                                        <code>$PORT</code>. Leave empty to run
                                        the package.json start script (Node) or
                                        the binary the build makes (Rust:{' '}
                                        <code>cargo build --release</code>,
                                        Go: <code>go install</code>).
                                    </p>
                                    <InputError
                                        message={form.errors.start_command}
                                    />
                                </div>

                                {form.data.type === 'go' ||
                                form.data.type === 'rust' ? (
                                    <div className="grid gap-2">
                                        <Label htmlFor="settings-build-with">
                                            Build with
                                        </Label>
                                        <select
                                            id="settings-build-with"
                                            className="h-9 w-full rounded-md border border-input bg-transparent px-2 text-sm shadow-xs"
                                            value={form.data.build_with}
                                            onChange={(e) =>
                                                form.setData(
                                                    'build_with',
                                                    e.target.value === 'docker'
                                                        ? 'docker'
                                                        : 'toolchain',
                                                )
                                            }
                                            disabled={!canUpdate}
                                        >
                                            <option value="toolchain">
                                                Toolchain on the server
                                            </option>
                                            <option value="docker">
                                                Dockerfile (container)
                                            </option>
                                        </select>
                                        <p className="text-xs text-muted-foreground">
                                            Toolchain: Upentra installs{' '}
                                            {form.data.type === 'rust'
                                                ? 'Rust (rustup)'
                                                : 'Go'}
                                            , builds the release binary on
                                            every deploy and keeps it running
                                            behind nginx. Dockerfile: a
                                            multi-stage build compiles the
                                            binary into an image that runs as
                                            a container.
                                        </p>
                                        <InputError
                                            message={form.errors.build_with}
                                        />
                                    </div>
                                ) : null}

                                {form.data.type === 'docker' ||
                                ((form.data.type === 'go' ||
                                    form.data.type === 'rust') &&
                                    form.data.build_with === 'docker') ? (
                                    <>
                                        {form.data.type !== 'docker' ? (
                                            <div className="grid gap-2">
                                                <Label htmlFor="settings-dockerfile">
                                                    Dockerfile path
                                                </Label>
                                                <Input
                                                    id="settings-dockerfile"
                                                    value={
                                                        form.data.dockerfile_path
                                                    }
                                                    onChange={(e) =>
                                                        form.setData(
                                                            'dockerfile_path',
                                                            e.target.value,
                                                        )
                                                    }
                                                    disabled={!canUpdate}
                                                    placeholder="services/api/Dockerfile"
                                                    className="font-mono text-sm"
                                                    spellCheck={false}
                                                />
                                                <p className="text-xs text-muted-foreground">
                                                    From the repository root;
                                                    its folder is the build
                                                    context. A multi-stage
                                                    build compiles the binary
                                                    and ships it in the final
                                                    image. Default{' '}
                                                    <code>Dockerfile</code>.
                                                </p>
                                                <InputError
                                                    message={
                                                        form.errors
                                                            .dockerfile_path
                                                    }
                                                />
                                            </div>
                                        ) : null}
                                        <div className="grid gap-2">
                                            <Label htmlFor="settings-container-port">
                                                Container port
                                            </Label>
                                            <Input
                                                id="settings-container-port"
                                                type="number"
                                                min={1}
                                                max={65535}
                                                value={form.data.container_port}
                                                onChange={(e) =>
                                                    form.setData(
                                                        'container_port',
                                                        e.target.value,
                                                    )
                                                }
                                                disabled={!canUpdate}
                                                placeholder="3000"
                                                className="font-mono text-sm"
                                            />
                                            <p className="text-xs text-muted-foreground">
                                                The port the container listens
                                                on; it also gets it as{' '}
                                                <code>PORT</code>. nginx
                                                proxies the app's domains to
                                                it.
                                            </p>
                                            <InputError
                                                message={
                                                    form.errors.container_port
                                                }
                                            />
                                        </div>
                                    </>
                                ) : null}

                                {buildBoost ? (
                                    <BuildBoostField
                                        boost={buildBoost}
                                        value={form.data.build_boost}
                                        onChange={(value) =>
                                            form.setData('build_boost', value)
                                        }
                                        disabled={!canUpdate}
                                        error={form.errors.build_boost}
                                    />
                                ) : null}

                                <div className="grid gap-2 sm:col-span-2">
                                    <Label htmlFor="settings-deploy-script">
                                        Custom Post-Deploy Commands (optional)
                                    </Label>
                                    <textarea
                                        id="settings-deploy-script"
                                        rows={3}
                                        value={form.data.deploy_script}
                                        onChange={(e) =>
                                            form.setData(
                                                'deploy_script',
                                                e.target.value,
                                            )
                                        }
                                        disabled={!canUpdate}
                                        placeholder="e.g. php artisan horizon:terminate"
                                        className="rounded-md border border-input bg-background p-3 font-mono text-xs"
                                    />
                                    <InputError
                                        message={form.errors.deploy_script}
                                    />
                                </div>
                            </>
                        ) : null}
                    </div>
                </section>

                {/* 3. SECURITY, HTTPS & ACCESS PROTECTION */}
                <section className="rounded-xl border bg-card p-6 shadow-2xs">
                    <h3 className="flex items-center gap-2 text-base font-semibold">
                        <Shield className="size-4 text-primary" />
                        Security, HTTPS &amp; Access Control
                    </h3>
                    <p className="mt-1 text-xs text-muted-foreground">
                        Traffic protection rules enforced directly at Nginx on{' '}
                        {app.server.name}. Let&apos;s Encrypt ACME renewal paths
                        always remain open.
                    </p>

                    <div className="mt-5 space-y-4">
                        <div className="flex items-start gap-3">
                            <Checkbox
                                id="settings-force-https"
                                checked={form.data.force_https}
                                onCheckedChange={(on) =>
                                    form.setData('force_https', on === true)
                                }
                                disabled={!canUpdate}
                            />
                            <div className="grid gap-0.5">
                                <Label htmlFor="settings-force-https">
                                    Force HTTPS Redirect (301)
                                </Label>
                                <p className="text-xs text-muted-foreground">
                                    Automatically redirect plain HTTP traffic to
                                    HTTPS on SSL-enabled domains.
                                </p>
                            </div>
                        </div>

                        <div className="flex items-start gap-3">
                            <Checkbox
                                id="settings-sec-headers"
                                checked={form.data.security_headers}
                                onCheckedChange={(on) =>
                                    form.setData(
                                        'security_headers',
                                        on === true,
                                    )
                                }
                                disabled={!canUpdate}
                            />
                            <div className="grid gap-0.5">
                                <Label htmlFor="settings-sec-headers">
                                    Enable HTTP Security Headers
                                </Label>
                                <p className="text-xs text-muted-foreground">
                                    Adds{' '}
                                    <code className="font-mono">
                                        X-Frame-Options: SAMEORIGIN
                                    </code>
                                    ,{' '}
                                    <code className="font-mono">
                                        X-Content-Type-Options: nosniff
                                    </code>
                                    , and{' '}
                                    <code className="font-mono">
                                        Referrer-Policy
                                    </code>
                                    .
                                </p>
                            </div>
                        </div>

                        <div className="flex items-start gap-3">
                            <Checkbox
                                id="settings-maintenance"
                                checked={form.data.maintenance_mode}
                                onCheckedChange={(on) =>
                                    form.setData(
                                        'maintenance_mode',
                                        on === true,
                                    )
                                }
                                disabled={!canUpdate}
                            />
                            <div className="grid gap-0.5">
                                <Label htmlFor="settings-maintenance">
                                    Maintenance Mode (HTTP 503)
                                </Label>
                                <p className="text-xs text-muted-foreground">
                                    Temporarily display a clean Scheduled
                                    Maintenance screen to visitors without
                                    stopping containers.
                                </p>
                            </div>
                        </div>

                        <div className="space-y-3 border-t pt-4">
                            <div className="flex items-start gap-3">
                                <Checkbox
                                    id="settings-basic-auth"
                                    checked={form.data.basic_auth_enabled}
                                    onCheckedChange={(on) =>
                                        form.setData(
                                            'basic_auth_enabled',
                                            on === true,
                                        )
                                    }
                                    disabled={!canUpdate}
                                />
                                <div className="grid gap-0.5">
                                    <Label htmlFor="settings-basic-auth">
                                        Password Protection (HTTP Basic Auth)
                                    </Label>
                                    <p className="text-xs text-muted-foreground">
                                        Require a browser username and password
                                        before visitors can view the site (ideal
                                        for staging or private tools).
                                    </p>
                                </div>
                            </div>

                            {form.data.basic_auth_enabled ? (
                                <div className="grid gap-4 pl-7 sm:grid-cols-2">
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="basic-auth-user">
                                            Username
                                        </Label>
                                        <Input
                                            id="basic-auth-user"
                                            value={form.data.basic_auth_user}
                                            onChange={(e) =>
                                                form.setData(
                                                    'basic_auth_user',
                                                    e.target.value,
                                                )
                                            }
                                            disabled={!canUpdate}
                                            placeholder="admin"
                                            className="font-mono text-sm"
                                        />
                                        <InputError
                                            message={
                                                form.errors.basic_auth_user
                                            }
                                        />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="basic-auth-pass">
                                            Password
                                        </Label>
                                        <Input
                                            id="basic-auth-pass"
                                            type="password"
                                            value={
                                                form.data.basic_auth_password
                                            }
                                            onChange={(e) =>
                                                form.setData(
                                                    'basic_auth_password',
                                                    e.target.value,
                                                )
                                            }
                                            disabled={!canUpdate}
                                            placeholder={
                                                app.hasBasicAuthPassword
                                                    ? '•••••••• (leave blank to keep current)'
                                                    : 'Minimum 6 characters'
                                            }
                                        />
                                        <InputError
                                            message={
                                                form.errors.basic_auth_password
                                            }
                                        />
                                    </div>
                                </div>
                            ) : null}
                        </div>
                    </div>
                </section>

                {canUpdate ? (
                    <div className="flex justify-end">
                        <Button
                            type="submit"
                            disabled={form.processing}
                            className="px-6"
                        >
                            {form.processing
                                ? 'Saving & Syncing…'
                                : 'Save Application Settings'}
                        </Button>
                    </div>
                ) : null}
            </form>

            {canUpdate && app.template === null ? (
                <RepositoryDialog
                    app={app}
                    open={repositoryOpen}
                    onOpenChange={setRepositoryOpen}
                />
            ) : null}

            {/* 4. GIT ACCESS & WEBHOOK */}
            {app.template === null ? (
                <section
                    aria-labelledby="git-access"
                    className="grid gap-4 rounded-xl border bg-card p-6 shadow-2xs"
                >
                    <h3 id="git-access" className="text-base font-semibold">
                        Git Deploy Key &amp; Webhook
                    </h3>
                    <div className="grid gap-2">
                        <div className="flex items-center justify-between">
                            <Label htmlFor="deploy-key">
                                Public SSH Deploy Key
                            </Label>
                            <button
                                type="button"
                                onClick={() => copy(app.deployKey)}
                                className="inline-flex items-center gap-1 text-xs font-medium text-primary hover:underline"
                            >
                                {copied === app.deployKey ? (
                                    <Check className="size-3.5 text-live" />
                                ) : (
                                    <Copy className="size-3.5" />
                                )}
                                {copied === app.deployKey
                                    ? 'Copied'
                                    : 'Copy Key'}
                            </button>
                        </div>
                        <textarea
                            id="deploy-key"
                            readOnly
                            value={app.deployKey}
                            rows={2}
                            className="rounded-md border bg-muted/40 p-2.5 font-mono text-xs break-all"
                        />
                        <p className="text-xs text-muted-foreground">
                            {app.repositoryProvider === 'github'
                                ? 'Added automatically to the repository as a read-only deploy key.'
                                : 'Add this as a read-only deploy key to your private Git repository.'}
                        </p>
                    </div>

                    <div className="grid gap-1.5">
                        <div className="flex items-center justify-between">
                            <Label>Push Webhook URL</Label>
                            <button
                                type="button"
                                onClick={() => copy(app.webhookUrl)}
                                className="inline-flex items-center gap-1 text-xs font-medium text-primary hover:underline"
                            >
                                {copied === app.webhookUrl ? (
                                    <Check className="size-3.5 text-live" />
                                ) : (
                                    <Copy className="size-3.5" />
                                )}
                                {copied === app.webhookUrl
                                    ? 'Copied'
                                    : 'Copy URL'}
                            </button>
                        </div>
                        <code className="truncate rounded-md border bg-muted/40 px-3 py-2 font-mono text-xs">
                            {app.webhookUrl}
                        </code>
                    </div>
                </section>
            ) : null}

            {/* 5. DANGER ZONE */}
            {canDelete ? (
                <section
                    aria-labelledby="delete-app"
                    className="grid gap-3 rounded-xl border border-halt/40 bg-halt/5 p-6"
                >
                    <h3 id="delete-app" className="font-semibold text-halt">
                        Delete Application
                    </h3>
                    <p className="text-sm text-muted-foreground">
                        Stops the app, removes its files and domains from{' '}
                        {app.server.name}, and deletes its deploy history. The
                        server itself stays intact.
                    </p>
                    <p className="text-sm font-medium text-halt">
                        Deletion permanently removes the site’s managed databases,
                        Docker volumes, and uploaded files.
                    </p>
                    <form
                        onSubmit={(event) => {
                            event.preventDefault();
                            router.cancelAll({
                                async: true,
                                prefetch: false,
                                sync: false,
                            });
                            remove.delete(`/apps/${app.ulid}`);
                        }}
                        className="flex max-w-lg flex-col gap-2"
                    >
                        <Label htmlFor="confirm-delete">
                            Type{' '}
                            <span className="font-mono font-semibold">
                                {app.name}
                            </span>{' '}
                            to confirm
                        </Label>
                        <div className="flex gap-2">
                            <Input
                                id="confirm-delete"
                                value={remove.data.confirm}
                                onChange={(e) =>
                                    remove.setData('confirm', e.target.value)
                                }
                                autoComplete="off"
                            />
                            <Button
                                variant="destructive"
                                disabled={
                                    remove.processing ||
                                    remove.data.confirm !== app.name
                                }
                            >
                                Delete App
                            </Button>
                        </div>
                        <InputError message={remove.errors.confirm} />
                    </form>
                </section>
            ) : null}
        </div>
    );
}

ShowApp.layout = {
    breadcrumbs: [{ title: 'Apps', href: '/apps' }],
};

/** "Built on Boost 8 GB · 6 min · $0.06" for a boosted deploy's row. */
function boostLine(usage: BuildBoostUsage): string {
    const parts = [`Built on Boost ${usage.size}`, `${usage.minutes} min`];
    parts.push(usage.cost ?? 'not charged');

    return parts.join(' · ');
}

function BuildBoostField({
    boost,
    value,
    onChange,
    disabled,
    error,
}: {
    boost: AppBuildBoost;
    value: string;
    onChange: (value: string) => void;
    disabled: boolean;
    error?: string;
}) {
    const reasons = [
        ...new Set(
            boost.sizes
                .map((size) => size.reason)
                .filter((reason): reason is string => reason !== null),
        ),
    ];

    return (
        <div className="grid gap-2 sm:col-span-2">
            <Label htmlFor="settings-build-boost">Build boost</Label>
            <select
                id="settings-build-boost"
                value={value}
                onChange={(e) => onChange(e.target.value)}
                disabled={disabled}
                className="h-9 rounded-md border border-input bg-background px-3 text-sm sm:max-w-xs"
            >
                <option value="">Off</option>
                {boost.sizes.map((size) => (
                    <option
                        key={size.value}
                        value={size.value}
                        disabled={size.reason !== null && value !== size.value}
                    >
                        {size.label}, ${size.price}/min
                    </option>
                ))}
            </select>
            {reasons.map((reason) => (
                <p key={reason} className="text-xs text-muted-foreground">
                    {reason}
                </p>
            ))}
            <p className="text-xs text-muted-foreground">
                Builds on a temporary machine and ships the result to this
                server. Typical Next.js build: 4–8 minutes.
                {boost.freeMinutesLeft > 0
                    ? ` ${boost.freeMinutesLeft} free minutes left this month.`
                    : ''}
            </p>
            <InputError message={error} />
        </div>
    );
}

/** Under an out-of-memory failure: retry once on a bigger machine, or keep using one. */
function BoostRetryActions({
    app,
    deploymentUlid,
    retry,
    canUpdate,
    error,
}: {
    app: AppDetail;
    deploymentUlid: string;
    retry: BoostRetry;
    canUpdate: boolean;
    error?: string;
}) {
    const label = retry.size === '8gb' ? '8 GB' : '16 GB';

    return (
        <div className="mt-3 flex flex-col gap-2">
            <div className="flex flex-wrap items-center gap-3">
                <Button
                    size="sm"
                    disabled={retry.reason !== null}
                    onClick={() =>
                        router.post(
                            `/apps/${app.ulid}/deployments/${deploymentUlid}/redeploy`,
                            { boost: retry.size },
                            { preserveScroll: true },
                        )
                    }
                >
                    Retry with Build boost {label} (about {retry.estimate})
                </Button>
                {canUpdate && retry.reason === null ? (
                    <button
                        type="button"
                        className="text-sm text-primary underline-offset-4 hover:underline"
                        onClick={() =>
                            router.put(
                                `/apps/${app.ulid}/build-boost`,
                                { build_boost: retry.size },
                                { preserveScroll: true },
                            )
                        }
                    >
                        Always use Build boost for this app
                    </button>
                ) : null}
            </div>
            {retry.reason !== null ? (
                <p className="text-xs text-muted-foreground">{retry.reason}</p>
            ) : null}
            <InputError message={error} />
        </div>
    );
}
