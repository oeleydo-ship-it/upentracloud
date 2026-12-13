import { Head, Link, router } from '@inertiajs/react';
import {
    AppWindow,
    ExternalLink,
    Loader2,
    TriangleAlert,
    GitBranch,
    Package,
    Plus,
    Server as ServerIcon,
    Star,
} from 'lucide-react';
import { Button } from '@/components/ui/button';
import { DeploymentStatusDot } from '@/components/upentra/deployment-status';
import { EmptyState } from '@/components/upentra/empty-state';
import { UptimeBadge } from '@/components/upentra/uptime';
import { useFavorites } from '@/hooks/use-favorites';
import type { AppSummary } from '@/types/apps';

type AppRemoval = {
    ulid: string;
    name: string;
    path: string;
    server: string | null;
    deletedAt: string | null;
    error: string | null;
    failedAt: string | null;
    canRetry: boolean;
};

export default function AppsIndex({
    apps,
    removals = [],
    can,
}: {
    apps: AppSummary[];
    removals?: AppRemoval[];
    can: { create: boolean };
}) {
    const { isFavorite, toggleFavorite } = useFavorites();

    return (
        <>
            <Head title="App Platform" />
            <div className="mx-auto flex w-full max-w-[1440px] flex-1 flex-col gap-6 p-6 lg:p-8">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <h1 className="text-3xl font-bold tracking-tight">
                            App Platform
                        </h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Applications deployed from Git repositories or
                            installed from one-click Marketplace templates.
                        </p>
                    </div>
                    {can.create && apps.length > 0 ? (
                        <div className="flex items-center gap-2">
                            <Button variant="outline" asChild>
                                <Link href="/marketplace">Marketplace</Link>
                            </Button>
                            <Button asChild>
                                <Link href="/apps/create">
                                    <Plus className="mr-1.5 size-4" />
                                    New App
                                </Link>
                            </Button>
                        </div>
                    ) : null}
                </div>

                {apps.length === 0 ? (
                    <EmptyState
                        title="Deploy your first app"
                        description="Deploy Laravel, Next.js, React, Node.js, Docker or static sites from Git, or launch WordPress and other stacks from the Marketplace."
                        action={
                            can.create ? (
                                <div className="flex gap-2">
                                    <Button asChild>
                                        <Link href="/apps/create">New App</Link>
                                    </Button>
                                    <Button variant="outline" asChild>
                                        <Link href="/marketplace">
                                            Browse Marketplace
                                        </Link>
                                    </Button>
                                </div>
                            ) : undefined
                        }
                    />
                ) : (
                    <div className="overflow-x-auto rounded-xl border bg-card shadow-2xs">
                        <table className="w-full min-w-[720px] text-left text-sm">
                            <thead className="border-b bg-muted/30 text-xs text-muted-foreground">
                                <tr>
                                    <th className="px-4 py-3 font-medium">
                                        Application
                                    </th>
                                    <th className="px-4 py-3 font-medium">
                                        Status
                                    </th>
                                    <th className="px-4 py-3 font-medium">
                                        Uptime
                                    </th>
                                    <th className="px-4 py-3 font-medium">
                                        Source
                                    </th>
                                    <th className="px-4 py-3 font-medium">
                                        Server
                                    </th>
                                    <th className="px-4 py-3 text-right font-medium">
                                        Actions
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {apps.map((app) => {
                                    const favId = `app:${app.ulid}`;
                                    const starred = isFavorite(favId);

                                    return (
                                        <tr
                                            key={app.ulid}
                                            className="transition-colors hover:bg-muted/20"
                                        >
                                            <td className="px-4 py-3.5">
                                                <div className="flex items-start gap-2.5">
                                                    <div className="mt-0.5 rounded-md bg-primary/10 p-1.5 text-primary">
                                                        <AppWindow className="size-4" />
                                                    </div>
                                                    <div>
                                                        <div className="flex items-center gap-2">
                                                            <Link
                                                                href={`/apps/${app.ulid}`}
                                                                className="font-semibold text-primary hover:underline"
                                                            >
                                                                {app.name}
                                                            </Link>
                                                            {app.maintenanceMode ? (
                                                                <span className="rounded-full bg-amber-500/15 px-2 py-0.5 text-[10px] font-medium text-amber-700 dark:text-amber-400">
                                                                    Maintenance
                                                                </span>
                                                            ) : null}
                                                        </div>
                                                        <div className="mt-0.5 text-xs text-muted-foreground">
                                                            {app.url ? (
                                                                <a
                                                                    href={
                                                                        app.url
                                                                    }
                                                                    target="_blank"
                                                                    rel="noreferrer"
                                                                    className="inline-flex items-center gap-1 font-mono hover:text-foreground hover:underline"
                                                                >
                                                                    {app.url.replace(
                                                                        /^https?:\/\//,
                                                                        '',
                                                                    )}
                                                                    <ExternalLink className="size-3" />
                                                                </a>
                                                            ) : (
                                                                app.typeLabel
                                                            )}
                                                        </div>
                                                    </div>
                                                </div>
                                            </td>
                                            <td className="px-4 py-3.5">
                                                <DeploymentStatusDot
                                                    status={app.latestStatus}
                                                />
                                            </td>
                                            <td className="px-4 py-3.5">
                                                <UptimeBadge
                                                    uptime={app.uptime}
                                                />
                                            </td>
                                            <td className="px-4 py-3.5 text-xs text-muted-foreground">
                                                {app.template ? (
                                                    <span className="inline-flex items-center gap-1.5 rounded-md border bg-muted/40 px-2 py-1 font-medium text-foreground">
                                                        <Package className="size-3.5 text-primary" />
                                                        {app.template.name}{' '}
                                                        {app.template.version}
                                                    </span>
                                                ) : (
                                                    <span className="inline-flex items-center gap-1.5 font-mono">
                                                        <GitBranch className="size-3.5 text-muted-foreground" />
                                                        {app.repository ??
                                                            app.typeLabel}{' '}
                                                        <span className="text-muted-foreground">
                                                            ({app.branch})
                                                        </span>
                                                    </span>
                                                )}
                                            </td>
                                            <td className="px-4 py-3.5">
                                                <Link
                                                    href={`/servers/${app.server.ulid}`}
                                                    className="inline-flex items-center gap-1.5 text-xs font-medium text-primary hover:underline"
                                                >
                                                    <ServerIcon className="size-3.5" />
                                                    {app.server.name}
                                                </Link>
                                            </td>
                                            <td className="px-4 py-3.5 text-right">
                                                <div className="inline-flex items-center gap-1.5">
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
                                                        className="rounded-md p-1.5 text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                                                    >
                                                        <Star
                                                            className={`size-4 ${
                                                                starred
                                                                    ? 'fill-amber-400 text-amber-400'
                                                                    : ''
                                                            }`}
                                                        />
                                                    </button>
                                                    <Button
                                                        size="sm"
                                                        variant="outline"
                                                        asChild
                                                    >
                                                        <Link
                                                            href={`/apps/${app.ulid}`}
                                                        >
                                                            Manage
                                                        </Link>
                                                    </Button>
                                                </div>
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}

                {removals.length > 0 ? (
                    <RemovalList removals={removals} />
                ) : null}
            </div>
        </>
    );
}

function RemovalList({ removals }: { removals: AppRemoval[] }) {
    return (
        <section className="rounded-xl border bg-card shadow-2xs">
            <div className="border-b px-4 py-3">
                <h2 className="text-sm font-semibold">Being removed</h2>
                <p className="text-xs text-muted-foreground">
                    Deleted apps whose files, processes and databases are still
                    being removed from their server.
                </p>
            </div>
            <ul className="divide-y">
                {removals.map((removal) => (
                    <li
                        key={removal.ulid}
                        className="flex flex-wrap items-start justify-between gap-3 px-4 py-3 text-sm"
                    >
                        <div className="min-w-0">
                            <div className="flex items-center gap-2 font-medium">
                                {removal.error ? (
                                    <TriangleAlert className="size-4 text-destructive" />
                                ) : (
                                    <Loader2 className="size-4 animate-spin text-muted-foreground" />
                                )}
                                {removal.name}
                                <span className="text-xs font-normal text-muted-foreground">
                                    {removal.error
                                        ? 'Clean-up failed'
                                        : 'Removing…'}
                                </span>
                            </div>
                            <div className="mt-0.5 font-mono text-xs text-muted-foreground">
                                {removal.server ? `${removal.server}: ` : ''}
                                {removal.path}
                            </div>
                            {removal.error ? (
                                <p className="mt-1 text-xs text-destructive">
                                    {removal.error}
                                </p>
                            ) : null}
                        </div>
                        {removal.error && removal.canRetry ? (
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() =>
                                    router.post(
                                        `/apps/${removal.ulid}/removal/retry`,
                                        {},
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                Retry clean-up
                            </Button>
                        ) : null}
                    </li>
                ))}
            </ul>
        </section>
    );
}

AppsIndex.layout = {
    breadcrumbs: [{ title: 'Apps', href: '/apps' }],
};
