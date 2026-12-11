import { router } from '@inertiajs/react';
import {
    Activity,
    Check,
    Copy,
    ExternalLink,
    Eye,
    EyeOff,
    Layers,
    PackagePlus,
    Radio,
    RefreshCw,
    Sparkles,
} from 'lucide-react';
import type { FormEvent } from 'react';
import { useCallback, useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import type {
    AppDetail,
    LaravelDashboard,
    LaravelDashboardName,
} from '@/types/apps';

type ServiceKey = 'queue' | 'horizon' | 'reverb';

type ServiceState =
    | 'off'
    | 'queued'
    | 'installing'
    | 'running'
    | 'problem'
    | 'unknown';

type ServiceStatus = { state: ServiceState; message: string };

type PluginStatus = { state: 'installing' | 'problem'; message: string };

// Installs run on the server in the background; the card asks again until they finish.
const POLL_MS = 10_000;

const BADGE: Record<
    ServiceState | 'checking',
    { label: string; className: string }
> = {
    off: { label: 'Off', className: 'bg-muted text-muted-foreground' },
    queued: {
        label: 'Queued',
        className: 'bg-sky-500/15 text-sky-700 dark:text-sky-400',
    },
    installing: {
        label: 'Installing…',
        className: 'bg-sky-500/15 text-sky-700 dark:text-sky-400',
    },
    checking: {
        label: 'Checking…',
        className: 'bg-muted text-muted-foreground',
    },
    running: {
        label: 'Active',
        className: 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-400',
    },
    problem: {
        label: 'Not running',
        className: 'bg-amber-500/15 text-amber-700 dark:text-amber-400',
    },
    unknown: { label: 'Unknown', className: 'bg-muted text-muted-foreground' },
};

const SERVICES: {
    key: ServiceKey;
    label: string;
    subtitle: string;
    command: string;
    icon: typeof Activity;
}[] = [
    {
        key: 'queue',
        label: 'Laravel Queue',
        subtitle: 'Background job worker managed by Supervisor',
        command: 'php artisan queue:work',
        icon: Layers,
    },
    {
        key: 'horizon',
        label: 'Laravel Horizon',
        subtitle:
            'Redis queue dashboard & supervisor (installs laravel/horizon)',
        command: 'php artisan horizon',
        icon: Activity,
    },
    {
        key: 'reverb',
        label: 'Laravel Reverb',
        subtitle: 'First-party WebSocket server (installs laravel/reverb)',
        command: 'php artisan reverb:start',
        icon: Radio,
    },
];

export function LaravelStackCard({
    app,
    isLive,
    canUpdate,
}: {
    app: AppDetail;
    isLive: boolean;
    canUpdate: boolean;
}) {
    const [busyKey, setBusyKey] = useState<string | null>(null);
    const [customPackage, setCustomPackage] = useState('');
    const services = app.laravelServices ?? {
        queue: false,
        horizon: false,
        reverb: false,
        reverbPort: null,
    };
    const anyEnabled = services.queue || services.horizon || services.reverb;
    // "Active" comes from the server (process running, /horizon registered), never the stored setting alone.
    const [status, setStatus] = useState<Record<
        ServiceKey,
        ServiceStatus
    > | null>(null);
    const [pluginStatus, setPluginStatus] = useState<
        Record<string, PluginStatus>
    >({});
    const [checking, setChecking] = useState(false);
    const anyPlugins = (app.laravelPlugins ?? []).length > 0;

    const checkStatus = useCallback(async (quiet = false) => {
        if (!isLive || (!anyEnabled && !anyPlugins)) {
            setStatus(null);
            setPluginStatus({});
            return;
        }
        if (!quiet) {
            setChecking(true);
        }
        try {
            const response = await fetch(
                `/apps/${app.ulid}/laravel/services/status`,
                { headers: { Accept: 'application/json' } },
            );
            if (!response.ok) {
                throw new Error(`Status check failed: ${response.status}`);
            }
            const json = await response.json();
            setStatus(json.services);
            setPluginStatus(json.plugins ?? {});
        } catch {
            if (!quiet) {
                setStatus(null);
            }
        } finally {
            setChecking(false);
        }
    }, [app.ulid, isLive, anyEnabled, anyPlugins]);

    useEffect(() => {
        void checkStatus();
    }, [
        checkStatus,
        services.queue,
        services.horizon,
        services.reverb,
        app.laravelPlugins,
    ]);

    const installRunning =
        Object.values(status ?? {}).some((s) => s.state === 'installing') ||
        Object.values(pluginStatus).some((s) => s.state === 'installing');

    useEffect(() => {
        if (!installRunning) {
            return;
        }
        const timer = window.setInterval(
            () => void checkStatus(true),
            POLL_MS,
        );
        return () => window.clearInterval(timer);
    }, [installRunning, checkStatus]);

    const stateOf = (key: ServiceKey): ServiceState | 'checking' => {
        if (!services[key]) {
            return 'off';
        }
        if (!isLive) {
            return 'queued';
        }
        if (checking) {
            return 'checking';
        }
        return status?.[key]?.state ?? 'unknown';
    };

    const catalog = app.laravelPluginCatalog ?? [];
    const customInstalled = (app.laravelPlugins ?? []).filter(
        (pkg) => !catalog.some((c) => c.package === pkg),
    );

    const toggleService = (service: ServiceKey, enabled: boolean) => {
        setBusyKey(`service:${service}:${enabled ? 'on' : 'off'}`);
        router.post(
            `/apps/${app.ulid}/laravel/service`,
            { service, enabled },
            {
                preserveScroll: true,
                onFinish: () => {
                    setBusyKey(null);
                    void checkStatus();
                },
            },
        );
    };

    const installPlugin = (pkg: string) => {
        const trimmed = pkg.trim().toLowerCase();
        if (!trimmed) {
            return;
        }
        setBusyKey(`plugin:${trimmed}`);
        router.post(
            `/apps/${app.ulid}/laravel/plugin`,
            { package: trimmed },
            {
                preserveScroll: true,
                onSuccess: () => {
                    if (trimmed === customPackage.trim().toLowerCase()) {
                        setCustomPackage('');
                    }
                },
                onFinish: () => {
                    setBusyKey(null);
                    void checkStatus();
                },
            },
        );
    };

    const submitCustom = (event: FormEvent) => {
        event.preventDefault();
        installPlugin(customPackage);
    };

    return (
        <section className="rounded-xl border bg-card p-6 shadow-2xs">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h2 className="flex items-center gap-2 text-base font-semibold">
                        <Sparkles className="size-4 text-primary" />
                        Laravel Services &amp; Plugins
                    </h2>
                    <p className="mt-1 text-xs text-muted-foreground">
                        {isLive
                            ? 'Install and manage Queue, Horizon, Reverb, and Composer plugins directly on your live release. They are installed again on every deploy.'
                            : 'Select Queue, Horizon, Reverb, and Laravel plugins now — they will be installed and started automatically when you deploy.'}
                    </p>
                </div>
                {isLive && anyEnabled ? (
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        className="h-7 px-2 text-xs"
                        disabled={checking}
                        onClick={() => void checkStatus()}
                    >
                        <RefreshCw
                            className={`size-3 ${checking ? 'animate-spin' : ''}`}
                        />
                        Check status
                    </Button>
                ) : null}
            </div>

            <div className="mt-5 grid gap-3 md:grid-cols-3">
                {SERVICES.map((svc) => {
                    const enabled = services[svc.key];
                    const installing = busyKey === `service:${svc.key}:on`;
                    const busy =
                        installing || busyKey === `service:${svc.key}:off`;
                    const state = stateOf(svc.key);
                    const badge = BADGE[state];
                    const detail =
                        state === 'problem' ||
                        state === 'unknown' ||
                        state === 'installing'
                            ? (status?.[svc.key]?.message ??
                              'Could not check the server.')
                            : null;
                    const Icon = svc.icon;
                    return (
                        <div
                            key={svc.key}
                            className="flex flex-col justify-between gap-3 rounded-lg border bg-background/60 p-4"
                        >
                            <div>
                                <div className="flex items-center justify-between gap-2">
                                    <span className="inline-flex items-center gap-1.5 text-sm font-semibold">
                                        <Icon className="size-4 text-primary" />
                                        {svc.label}
                                    </span>
                                    <span
                                        className={`rounded-full px-2 py-0.5 text-[11px] font-medium ${badge.className}`}
                                    >
                                        {badge.label}
                                    </span>
                                </div>
                                <p className="mt-1.5 text-xs text-muted-foreground">
                                    {svc.subtitle}
                                </p>
                                <p className="mt-2 font-mono text-[11px] text-muted-foreground">
                                    {svc.key === 'reverb' && services.reverbPort
                                        ? `${svc.command} --port=${services.reverbPort}`
                                        : svc.command}
                                </p>
                                {detail !== null ? (
                                    <p className="mt-2 rounded-md bg-amber-500/10 px-2 py-1.5 text-[11px] text-amber-800 dark:text-amber-300">
                                        {detail}
                                    </p>
                                ) : null}
                                {svc.key === 'reverb' && enabled ? (
                                    <p className="mt-2 text-[11px] text-muted-foreground">
                                        nginx sends <code>/app/</code> and{' '}
                                        <code>/apps/</code> on your domain to
                                        Reverb over 443. Build your frontend
                                        again so Echo picks up the{' '}
                                        <code>VITE_REVERB_*</code> values.
                                    </p>
                                ) : null}
                                {svc.key === 'horizon' &&
                                enabled &&
                                app.laravelDashboards?.horizon ? (
                                    <DashboardAccess
                                        name="horizon"
                                        appUlid={app.ulid}
                                        dashboard={
                                            app.laravelDashboards.horizon
                                        }
                                        isLive={isLive}
                                        canUpdate={canUpdate}
                                        disabled={busyKey !== null}
                                    />
                                ) : null}
                            </div>
                            {canUpdate &&
                            enabled &&
                            isLive &&
                            state === 'problem' ? (
                                <Button
                                    type="button"
                                    size="sm"
                                    disabled={busyKey !== null}
                                    onClick={() => toggleService(svc.key, true)}
                                >
                                    {installing ? 'Repairing…' : 'Repair'}
                                </Button>
                            ) : null}
                            {canUpdate ? (
                                <Button
                                    type="button"
                                    size="sm"
                                    variant={enabled ? 'outline' : 'default'}
                                    disabled={busy || busyKey !== null}
                                    onClick={() =>
                                        toggleService(svc.key, !enabled)
                                    }
                                >
                                    {busy && !(installing && enabled)
                                        ? enabled
                                            ? 'Removing…'
                                            : 'Installing…'
                                        : enabled
                                          ? 'Disable'
                                          : isLive
                                            ? 'Install & Enable'
                                            : 'Enable'}
                                </Button>
                            ) : null}
                        </div>
                    );
                })}
            </div>

            <div className="mt-6 border-t pt-5">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <h3 className="flex items-center gap-1.5 text-sm font-semibold">
                        <PackagePlus className="size-4 text-primary" />
                        Laravel Plugins
                    </h3>
                    {canUpdate ? (
                        <form
                            onSubmit={submitCustom}
                            className="flex w-full max-w-sm items-center gap-2"
                        >
                            <Input
                                value={customPackage}
                                onChange={(e) =>
                                    setCustomPackage(e.target.value)
                                }
                                placeholder="vendor/package (e.g. spatie/laravel-backup)"
                                className="h-8 font-mono text-xs"
                                autoComplete="off"
                                spellCheck={false}
                            />
                            <Button
                                type="submit"
                                size="sm"
                                variant="outline"
                                disabled={
                                    !customPackage.trim() || busyKey !== null
                                }
                            >
                                Install
                            </Button>
                        </form>
                    ) : null}
                </div>

                <div className="mt-3 grid gap-2.5 sm:grid-cols-2 lg:grid-cols-3">
                    {catalog.map((plugin) => {
                        const busy = busyKey === `plugin:${plugin.package}`;
                        const live = pluginStatus[plugin.package];
                        return (
                            <div
                                key={plugin.package}
                                className="flex items-start justify-between gap-3 rounded-lg border bg-background/60 p-3"
                            >
                                <div className="min-w-0">
                                    <div className="text-xs font-semibold">
                                        {plugin.name}
                                    </div>
                                    <div className="truncate font-mono text-[11px] text-muted-foreground">
                                        {plugin.package}
                                    </div>
                                    <p className="mt-1 text-[11px] text-muted-foreground">
                                        {plugin.description}
                                    </p>
                                    {plugin.package === 'laravel/pulse' &&
                                    plugin.installed &&
                                    app.laravelDashboards?.pulse ? (
                                        <DashboardAccess
                                            name="pulse"
                                            appUlid={app.ulid}
                                            dashboard={
                                                app.laravelDashboards.pulse
                                            }
                                            isLive={isLive}
                                            canUpdate={canUpdate}
                                            disabled={busyKey !== null}
                                        />
                                    ) : null}
                                    {live?.state === 'problem' ? (
                                        <p className="mt-2 rounded-md bg-amber-500/10 px-2 py-1.5 text-[11px] text-amber-800 dark:text-amber-300">
                                            {live.message}
                                        </p>
                                    ) : null}
                                </div>
                                {plugin.installed && live === undefined ? (
                                    <span className="shrink-0 rounded-full bg-emerald-500/15 px-2 py-0.5 text-[11px] font-medium text-emerald-700 dark:text-emerald-400">
                                        {isLive ? 'Installed' : 'Queued'}
                                    </span>
                                ) : plugin.installed &&
                                  live?.state === 'installing' ? (
                                    <span className="shrink-0 rounded-full bg-sky-500/15 px-2 py-0.5 text-[11px] font-medium text-sky-700 dark:text-sky-400">
                                        Installing…
                                    </span>
                                ) : canUpdate ? (
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        className="h-7 shrink-0 px-2.5 text-xs"
                                        disabled={busy || busyKey !== null}
                                        onClick={() =>
                                            installPlugin(plugin.package)
                                        }
                                    >
                                        {busy
                                            ? 'Installing…'
                                            : live?.state === 'problem'
                                              ? 'Retry'
                                              : 'Install'}
                                    </Button>
                                ) : null}
                            </div>
                        );
                    })}

                    {customInstalled.map((pkg) => (
                        <div
                            key={pkg}
                            className="flex items-center justify-between gap-3 rounded-lg border bg-background/60 p-3"
                        >
                            <div className="min-w-0 truncate font-mono text-xs font-medium">
                                {pkg}
                            </div>
                            <span
                                className={`shrink-0 rounded-full px-2 py-0.5 text-[11px] font-medium ${
                                    pluginStatus[pkg]?.state === 'problem'
                                        ? 'bg-amber-500/15 text-amber-700 dark:text-amber-400'
                                        : pluginStatus[pkg]?.state ===
                                            'installing'
                                          ? 'bg-sky-500/15 text-sky-700 dark:text-sky-400'
                                          : 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-400'
                                }`}
                                title={pluginStatus[pkg]?.message}
                            >
                                {pluginStatus[pkg]?.state === 'problem'
                                    ? 'Failed'
                                    : pluginStatus[pkg]?.state === 'installing'
                                      ? 'Installing…'
                                      : isLive
                                        ? 'Installed'
                                        : 'Queued'}
                            </span>
                        </div>
                    ))}
                </div>
            </div>
        </section>
    );
}

/**
 * Link to a dashboard on the deployed app (/horizon, /pulse) plus the username and password nginx asks for there.
 * The password is fetched on demand (and audited) rather than sent with the page.
 */
function DashboardAccess({
    name,
    appUlid,
    dashboard,
    isLive,
    canUpdate,
    disabled,
}: {
    name: LaravelDashboardName;
    appUlid: string;
    dashboard: LaravelDashboard;
    isLive: boolean;
    canUpdate: boolean;
    disabled: boolean;
}) {
    const label = name === 'horizon' ? 'Horizon' : 'Pulse';
    const [password, setPassword] = useState<string | null>(null);
    const [shown, setShown] = useState(false);
    const [loading, setLoading] = useState(false);
    const [copied, setCopied] = useState(false);
    const [regenerating, setRegenerating] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const fetchPassword = async (): Promise<string | null> => {
        if (password !== null) {
            return password;
        }
        setLoading(true);
        setError(null);
        try {
            const response = await fetch(
                `/apps/${appUlid}/laravel/${name}/credentials`,
                { headers: { Accept: 'application/json' } },
            );
            const json = await response.json();
            if (!response.ok) {
                setError(json.error ?? `Could not load the ${label} password.`);
                return null;
            }
            setPassword(json.password);
            return json.password as string;
        } catch {
            setError(`Could not load the ${label} password.`);
            return null;
        } finally {
            setLoading(false);
        }
    };

    const toggleShown = async () => {
        if (shown) {
            setShown(false);
            return;
        }
        if ((await fetchPassword()) !== null) {
            setShown(true);
        }
    };

    const copy = async () => {
        const value = await fetchPassword();
        if (value === null) {
            return;
        }
        await navigator.clipboard.writeText(value);
        setCopied(true);
        window.setTimeout(() => setCopied(false), 1500);
    };

    const regenerate = () => {
        if (
            dashboard.hasPassword &&
            !window.confirm(
                `Generate a new ${label} password? The current one stops working.`,
            )
        ) {
            return;
        }
        setRegenerating(true);
        router.post(
            `/apps/${appUlid}/laravel/${name}/password`,
            {},
            {
                preserveScroll: true,
                onSuccess: () => {
                    setPassword(null);
                    setShown(false);
                },
                onFinish: () => setRegenerating(false),
            },
        );
    };

    return (
        <div className="mt-3 space-y-2 rounded-md border bg-muted/40 p-3 text-xs">
            {isLive && dashboard.url ? (
                <a
                    href={dashboard.url}
                    target="_blank"
                    rel="noreferrer"
                    className="inline-flex items-center gap-1 font-medium text-primary hover:underline"
                >
                    Open {label}
                    <ExternalLink className="size-3" />
                </a>
            ) : (
                <p className="text-muted-foreground">
                    {isLive
                        ? `Add a domain to open the ${label} dashboard.`
                        : `The dashboard opens at /${name} after the first deploy.`}
                </p>
            )}

            {dashboard.hasPassword ? (
                <dl className="grid grid-cols-[auto_1fr] items-center gap-x-3 gap-y-1.5">
                    <dt className="text-muted-foreground">Username</dt>
                    <dd className="font-mono">{dashboard.username}</dd>
                    <dt className="text-muted-foreground">Password</dt>
                    <dd className="flex min-w-0 items-center gap-1">
                        <span className="min-w-12 truncate font-mono">
                            {shown && password ? password : '••••••••'}
                        </span>
                        {canUpdate ? (
                            <>
                                <Button
                                    type="button"
                                    size="icon"
                                    variant="ghost"
                                    className="size-6 shrink-0"
                                    disabled={loading}
                                    onClick={toggleShown}
                                    aria-label={
                                        shown
                                            ? `Hide ${label} password`
                                            : `Show ${label} password`
                                    }
                                >
                                    {shown ? (
                                        <EyeOff className="size-3.5" />
                                    ) : (
                                        <Eye className="size-3.5" />
                                    )}
                                </Button>
                                <Button
                                    type="button"
                                    size="icon"
                                    variant="ghost"
                                    className="size-6 shrink-0"
                                    disabled={loading}
                                    onClick={copy}
                                    aria-label={`Copy ${label} password`}
                                >
                                    {copied ? (
                                        <Check className="size-3.5 text-emerald-600" />
                                    ) : (
                                        <Copy className="size-3.5" />
                                    )}
                                </Button>
                            </>
                        ) : null}
                    </dd>
                </dl>
            ) : (
                <p className="text-muted-foreground">
                    No dashboard password yet. Generate one to protect /{name}.
                </p>
            )}

            {error ? <p className="text-destructive">{error}</p> : null}

            {canUpdate ? (
                <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    className="h-7 px-2 text-xs"
                    disabled={regenerating || disabled}
                    onClick={regenerate}
                >
                    <RefreshCw
                        className={`size-3 ${regenerating ? 'animate-spin' : ''}`}
                    />
                    {dashboard.hasPassword
                        ? 'Regenerate password'
                        : 'Generate password'}
                </Button>
            ) : null}
        </div>
    );
}
