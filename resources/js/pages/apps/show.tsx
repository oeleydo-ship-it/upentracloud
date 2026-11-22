import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useEcho } from '@laravel/echo-react';
import { ExternalLink } from 'lucide-react';
import type { FormEvent } from 'react';
import { useEffect, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { DeploymentLog } from '@/components/upentra/deployment-log';
import { DeploymentStatusDot } from '@/components/upentra/deployment-status';
import { DomainsPanel } from '@/components/upentra/domains-panel';
import { EnvEditor } from '@/components/upentra/env-editor';
import { cn } from '@/lib/utils';
import { RUNNING_STATES } from '@/types/apps';
import type {
    AppDetail,
    AppDomain,
    DeploymentSummary,
    EnvVariable,
    LatestDeployment,
    Option,
    StageName,
} from '@/types/apps';

type Tab = 'deployments' | 'environment' | 'domains' | 'settings';

const TABS: { key: Tab; label: string }[] = [
    { key: 'deployments', label: 'Deployments' },
    { key: 'environment', label: 'Environment' },
    { key: 'domains', label: 'Domains' },
    { key: 'settings', label: 'Settings' },
];

const triggerLabel: Record<DeploymentSummary['trigger'], string> = {
    manual: 'Manual',
    push: 'Push',
    rollback: 'Rollback',
    redeploy: 'Redeploy',
    api: 'API',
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

export default function ShowApp({
    app,
    latestDeployment,
    deployments,
    domains,
    environment,
    types,
    can,
}: {
    app: AppDetail;
    latestDeployment: LatestDeployment | null;
    deployments: DeploymentSummary[];
    domains: AppDomain[];
    environment: EnvVariable[];
    types: Option[];
    can: {
        update: boolean;
        deploy: boolean;
        manageDomains: boolean;
        delete: boolean;
    };
}) {
    const [tab, setTab] = useState<Tab>('deployments');
    // Live chunks received since `latestDeployment` was last loaded, by stage.
    const [live, setLive] = useState<Partial<Record<StageName, string>>>({});
    useEffect(() => setLive({}), [latestDeployment]);
    const running =
        latestDeployment !== null &&
        RUNNING_STATES.includes(latestDeployment.status);
    const reloadProps = {
        only: ['app', 'latestDeployment', 'deployments', 'domains'],
    };

    useEcho<{ deploymentUlid: string; stage: StageName; chunk: string }>(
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
    useEcho(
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

    return (
        <>
            <Head title={app.name} />
            <div className="flex flex-1 flex-col gap-8 p-6 lg:p-8">
                <header className="flex flex-wrap items-start justify-between gap-4">
                    <div className="flex min-w-0 flex-col gap-1">
                        <h1 className="text-3xl font-semibold tracking-tight">
                            {app.name}
                        </h1>
                        <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-muted-foreground">
                            <DeploymentStatusDot
                                status={latestDeployment?.status ?? null}
                            />
                            <span>{app.typeLabel}</span>
                            {app.template ? (
                                <Link
                                    href={`/marketplace/${app.template.slug}`}
                                    className="hover:underline"
                                >
                                    Installed from {app.template.name}{' '}
                                    {app.template.version}
                                </Link>
                            ) : (
                                <span>
                                    <span className="font-mono text-xs">
                                        {app.repository}
                                    </span>{' '}
                                    ({app.branch})
                                </span>
                            )}
                            <Link
                                href={`/servers/${app.server.ulid}`}
                                className="hover:underline"
                            >
                                {app.server.name}
                            </Link>
                        </div>
                        {app.url ? (
                            <a
                                href={app.url}
                                target="_blank"
                                rel="noreferrer"
                                className="mt-1 inline-flex w-fit items-center gap-1.5 font-mono text-sm text-foreground hover:underline"
                            >
                                {app.url.replace(/^https?:\/\//, '')}
                                <ExternalLink
                                    className="size-3.5"
                                    aria-hidden
                                />
                            </a>
                        ) : null}
                    </div>
                    {can.deploy ? (
                        <Button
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
                </header>

                {latestDeployment ? (
                    <section
                        aria-labelledby="latest"
                        className="flex max-w-6xl flex-col gap-4"
                    >
                        <div className="flex flex-wrap items-baseline justify-between gap-2">
                            <h2 id="latest" className="text-base font-semibold">
                                {latestDeployment.commitMessage ??
                                    'Latest deploy'}
                            </h2>
                            <span className="text-sm text-muted-foreground">
                                {triggerLabel[latestDeployment.trigger]}
                                {latestDeployment.by
                                    ? ` by ${latestDeployment.by}`
                                    : ''}
                                {latestDeployment.commitSha ? (
                                    <span className="ml-2 font-mono text-xs">
                                        {latestDeployment.commitSha.slice(0, 7)}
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
                                <p className="mt-1">
                                    {latestDeployment.failureReason}
                                </p>
                            </div>
                        ) : null}
                        {latestDeployment.status === 'queued' ? (
                            <p className="text-muted-foreground">
                                Waiting to start…
                            </p>
                        ) : null}
                        <DeploymentLog
                            key={latestDeployment.ulid}
                            stages={latestDeployment.stages}
                            live={live}
                        />
                    </section>
                ) : (
                    <section className="max-w-6xl rounded-lg border border-dashed p-6">
                        <p className="font-medium">Not deployed yet</p>
                        <p className="mt-1 text-muted-foreground">
                            {app.repositoryProvider === 'git'
                                ? 'If the repository is private, add the deploy key from Settings to it first. Then deploy.'
                                : 'Set any environment variables first if the app needs them, then deploy.'}
                        </p>
                    </section>
                )}

                <div className="flex max-w-6xl flex-col gap-6">
                    <div
                        role="tablist"
                        aria-label="App sections"
                        className="flex gap-1 overflow-x-auto overflow-y-hidden border-b"
                    >
                        {TABS.map((t) => (
                            <button
                                key={t.key}
                                id={`tab-${t.key}`}
                                type="button"
                                role="tab"
                                aria-selected={tab === t.key}
                                aria-controls={`panel-${t.key}`}
                                onClick={() => setTab(t.key)}
                                className={cn(
                                    '-mb-px border-b-2 px-3 py-2 text-sm whitespace-nowrap',
                                    tab === t.key
                                        ? 'border-foreground font-medium text-foreground'
                                        : 'border-transparent text-muted-foreground hover:text-foreground',
                                )}
                            >
                                {t.label}
                            </button>
                        ))}
                    </div>

                    <div
                        role="tabpanel"
                        id={`panel-${tab}`}
                        aria-labelledby={`tab-${tab}`}
                    >
                        {tab === 'deployments' ? (
                            <DeploymentsTable
                                appUlid={app.ulid}
                                deployments={deployments}
                                canDeploy={can.deploy}
                                isTemplate={app.template !== null}
                            />
                        ) : null}
                        {tab === 'environment' ? (
                            <EnvEditor
                                appUlid={app.ulid}
                                variables={environment}
                                canEdit={can.update}
                            />
                        ) : null}
                        {tab === 'domains' ? (
                            <DomainsPanel
                                appUlid={app.ulid}
                                domains={domains}
                                serverIp={app.serverIp}
                                canManage={can.manageDomains}
                            />
                        ) : null}
                        {tab === 'settings' ? (
                            <SettingsPanel
                                app={app}
                                types={types}
                                canUpdate={can.update}
                                canDelete={can.delete}
                            />
                        ) : null}
                    </div>
                </div>
            </div>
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
            <div className="overflow-x-auto">
                <table className="w-full min-w-[760px] border-y bg-card text-left">
                    <thead className="text-muted-foreground">
                        <tr className="border-b">
                            <th className="px-3 py-2 font-medium">Commit</th>
                            <th className="px-3 py-2 font-medium">Status</th>
                            <th className="px-3 py-2 font-medium">Started</th>
                            <th className="px-3 py-2 font-medium">Took</th>
                            <th className="px-3 py-2 font-medium">
                                <span className="sr-only">Actions</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {deployments.map((d) => (
                            <tr key={d.ulid} className="border-b last:border-0">
                                <td className="max-w-[22rem] px-3 py-2.5">
                                    <div className="truncate">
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
                                </td>
                                <td className="px-3 py-2.5">
                                    <DeploymentStatusDot
                                        status={d.status}
                                        live={d.ulid === liveUlid}
                                    />
                                </td>
                                <td className="px-3 py-2.5 text-muted-foreground">
                                    {when(d.createdAt)}
                                </td>
                                <td className="px-3 py-2.5 text-muted-foreground tabular-nums">
                                    {duration(d)}
                                </td>
                                <td className="px-3 py-2.5 text-right">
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
    canUpdate,
    canDelete,
}: {
    app: AppDetail;
    types: Option[];
    canUpdate: boolean;
    canDelete: boolean;
}) {
    const form = useForm({
        branch: app.branch,
        auto_deploy: app.autoDeploy,
        health_check_path: app.healthCheckPath,
        type: app.type,
    });
    const remove = useForm({ confirm: '' });

    const save = (event: FormEvent) => {
        event.preventDefault();
        form.patch(`/apps/${app.ulid}`, { preserveScroll: true });
    };

    return (
        <div className="flex max-w-3xl flex-col gap-10">
            <form onSubmit={save} className="grid gap-5 sm:grid-cols-2">
                {app.template === null ? (
                    <>
                        <div className="grid gap-2">
                            <Label htmlFor="settings-branch">Branch</Label>
                            <Input
                                id="settings-branch"
                                value={form.data.branch}
                                onChange={(e) =>
                                    form.setData('branch', e.target.value)
                                }
                                disabled={!canUpdate}
                                className="font-mono text-sm"
                                spellCheck={false}
                            />
                            <InputError message={form.errors.branch} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="settings-type">Type</Label>
                            <select
                                id="settings-type"
                                value={form.data.type}
                                onChange={(e) =>
                                    form.setData('type', e.target.value)
                                }
                                disabled={!canUpdate}
                                className="h-9 rounded-md border border-input bg-card px-2"
                            >
                                {types.map((t) => (
                                    <option key={t.value} value={t.value}>
                                        {t.label}
                                    </option>
                                ))}
                            </select>
                            <InputError message={form.errors.type} />
                        </div>
                    </>
                ) : null}
                <div className="grid gap-2">
                    <Label htmlFor="settings-health">Health check path</Label>
                    <Input
                        id="settings-health"
                        value={form.data.health_check_path}
                        onChange={(e) =>
                            form.setData('health_check_path', e.target.value)
                        }
                        disabled={!canUpdate}
                        className="font-mono text-sm"
                        spellCheck={false}
                    />
                    <p className="text-xs text-muted-foreground">
                        Each new release must answer here with a 2xx or 3xx
                        before it gets traffic.
                    </p>
                    <InputError message={form.errors.health_check_path} />
                </div>
                {app.template === null ? (
                    <div className="flex items-start gap-2 pt-7">
                        <Checkbox
                            id="settings-auto"
                            checked={form.data.auto_deploy}
                            onCheckedChange={(checked) =>
                                form.setData('auto_deploy', checked === true)
                            }
                            disabled={!canUpdate}
                        />
                        <div className="grid gap-1">
                            <Label htmlFor="settings-auto">
                                Deploy on every push
                            </Label>
                            <p className="text-xs text-muted-foreground">
                                Pushes to {form.data.branch || 'the branch'}{' '}
                                start a deploy.
                            </p>
                        </div>
                    </div>
                ) : null}
                {canUpdate ? (
                    <div className="sm:col-span-2">
                        <Button disabled={form.processing}>
                            Save settings
                        </Button>
                    </div>
                ) : null}
            </form>

            {app.template === null ? (
                <section aria-labelledby="git-access" className="grid gap-4">
                    <h3 id="git-access" className="text-base font-semibold">
                        Git access
                    </h3>
                    <div className="grid gap-2">
                        <Label htmlFor="deploy-key">Deploy key</Label>
                        <textarea
                            id="deploy-key"
                            readOnly
                            value={app.deployKey}
                            rows={2}
                            className="rounded-md border bg-mist p-2 font-mono text-xs break-all dark:bg-background"
                        />
                        <p className="text-xs text-muted-foreground">
                            {app.repositoryProvider === 'github'
                                ? 'Added to the repository as a read-only deploy key.'
                                : 'Add this as a read-only deploy key to a private repository.'}
                        </p>
                    </div>
                    {app.repositoryProvider === 'git' ? (
                        <p className="text-sm text-muted-foreground">
                            To deploy on every push, connect GitHub and create
                            the app from the repository picker.
                        </p>
                    ) : null}
                </section>
            ) : null}

            {canDelete ? (
                <section
                    aria-labelledby="delete-app"
                    className="grid gap-3 rounded-lg border border-halt/40 p-4"
                >
                    <h3 id="delete-app" className="font-semibold text-halt">
                        Delete app
                    </h3>
                    <p className="text-muted-foreground">
                        Stops the app, removes its files and domains from{' '}
                        {app.server.name} and deletes its deploy history. The
                        server stays.
                    </p>
                    {app.template ? (
                        <p className="font-medium text-halt">
                            This permanently deletes the app's data: its
                            databases and uploaded files. It can't be undone.
                        </p>
                    ) : null}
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
                            Type {app.name} to confirm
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
                                Delete app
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
