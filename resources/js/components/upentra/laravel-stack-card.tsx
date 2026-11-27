import { router } from '@inertiajs/react';
import {
    Activity,
    Layers,
    PackagePlus,
    Radio,
    Sparkles,
} from 'lucide-react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import type { AppDetail } from '@/types/apps';

type ServiceKey = 'queue' | 'horizon' | 'reverb';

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
        subtitle: 'Redis queue dashboard & supervisor (installs laravel/horizon)',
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
    const catalog = app.laravelPluginCatalog ?? [];
    const customInstalled = (app.laravelPlugins ?? []).filter(
        (pkg) => !catalog.some((c) => c.package === pkg),
    );

    const toggleService = (service: ServiceKey, enabled: boolean) => {
        setBusyKey(`service:${service}`);
        router.post(
            `/apps/${app.ulid}/laravel/service`,
            { service, enabled },
            {
                preserveScroll: true,
                onFinish: () => setBusyKey(null),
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
                onFinish: () => setBusyKey(null),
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
                            ? 'Install and manage Queue, Horizon, Reverb, and Composer plugins directly on your live release.'
                            : 'Select Queue, Horizon, Reverb, and Laravel plugins now — they will be installed and started automatically when you deploy.'}
                    </p>
                </div>
            </div>

            <div className="mt-5 grid gap-3 md:grid-cols-3">
                {SERVICES.map((svc) => {
                    const enabled = services[svc.key];
                    const busy = busyKey === `service:${svc.key}`;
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
                                        className={`rounded-full px-2 py-0.5 text-[11px] font-medium ${
                                            enabled
                                                ? 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-400'
                                                : 'bg-muted text-muted-foreground'
                                        }`}
                                    >
                                        {enabled
                                            ? isLive
                                                ? 'Active'
                                                : 'Queued'
                                            : 'Off'}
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
                            </div>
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
                                    {busy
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
                                </div>
                                {plugin.installed ? (
                                    <span className="shrink-0 rounded-full bg-emerald-500/15 px-2 py-0.5 text-[11px] font-medium text-emerald-700 dark:text-emerald-400">
                                        {isLive ? 'Installed' : 'Queued'}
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
                                        {busy ? 'Installing…' : 'Install'}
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
                            <span className="shrink-0 rounded-full bg-emerald-500/15 px-2 py-0.5 text-[11px] font-medium text-emerald-700 dark:text-emerald-400">
                                {isLive ? 'Installed' : 'Queued'}
                            </span>
                        </div>
                    ))}
                </div>
            </div>
        </section>
    );
}
