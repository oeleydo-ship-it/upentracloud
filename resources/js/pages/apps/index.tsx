import { Head, Link } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { DeploymentStatusDot } from '@/components/upentra/deployment-status';
import { EmptyState } from '@/components/upentra/empty-state';
import type { AppSummary } from '@/types/apps';

export default function AppsIndex({
    apps,
    can,
}: {
    apps: AppSummary[];
    can: { create: boolean };
}) {
    return (
        <>
            <Head title="Apps" />
            <div className="flex flex-1 flex-col gap-6 p-6 lg:p-8">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <h1 className="text-3xl font-semibold tracking-tight">
                            Apps
                        </h1>
                        <p className="mt-1 text-muted-foreground">
                            What you deploy from Git to your servers.
                        </p>
                    </div>
                    {can.create && apps.length > 0 ? (
                        <Button asChild>
                            <Link href="/apps/create">New app</Link>
                        </Button>
                    ) : null}
                </div>

                {apps.length === 0 ? (
                    <EmptyState
                        title="Deploy your first app"
                        description="Laravel, Next.js, React, Node.js, Docker or a static site, from GitHub or any Git URL."
                        action={
                            can.create ? (
                                <Button asChild>
                                    <Link href="/apps/create">New app</Link>
                                </Button>
                            ) : undefined
                        }
                    />
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[720px] border-y bg-card text-left">
                            <thead className="text-muted-foreground">
                                <tr className="border-b">
                                    <th className="px-3 py-2 font-medium">
                                        Name
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Last deploy
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Source
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Server
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {apps.map((app) => (
                                    <tr
                                        key={app.ulid}
                                        className="border-b last:border-0 hover:bg-accent/50"
                                    >
                                        <td className="px-3 py-2.5">
                                            <Link
                                                href={`/apps/${app.ulid}`}
                                                className="font-medium hover:underline"
                                            >
                                                {app.name}
                                            </Link>
                                            <div className="text-xs text-muted-foreground">
                                                {app.url ? (
                                                    <span className="font-mono">
                                                        {app.url.replace(
                                                            /^https?:\/\//,
                                                            '',
                                                        )}
                                                    </span>
                                                ) : (
                                                    app.typeLabel
                                                )}
                                            </div>
                                        </td>
                                        <td className="px-3 py-2.5">
                                            <DeploymentStatusDot
                                                status={app.latestStatus}
                                            />
                                        </td>
                                        <td className="px-3 py-2.5 text-muted-foreground">
                                            <span className="font-mono text-xs">
                                                {app.repository}
                                            </span>{' '}
                                            <span className="text-xs">
                                                ({app.branch})
                                            </span>
                                        </td>
                                        <td className="px-3 py-2.5">
                                            <Link
                                                href={`/servers/${app.server.ulid}`}
                                                className="hover:underline"
                                            >
                                                {app.server.name}
                                            </Link>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>
        </>
    );
}

AppsIndex.layout = {
    breadcrumbs: [{ title: 'Apps', href: '/apps' }],
};
