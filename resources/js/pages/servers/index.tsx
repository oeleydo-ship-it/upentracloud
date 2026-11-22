import { Head, Link } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { EmptyState } from '@/components/upentra/empty-state';
import { ServerStatusDot } from '@/components/upentra/server-status';
import type { ServerSummary } from '@/types/servers';

export default function ServersIndex({
    servers,
    can,
}: {
    servers: ServerSummary[];
    can: { create: boolean };
}) {
    return (
        <>
            <Head title="Servers" />
            <div className="flex flex-1 flex-col gap-6 p-6 lg:p-8">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <h1 className="text-3xl font-semibold tracking-tight">
                            Servers
                        </h1>
                        <p className="mt-1 text-muted-foreground">
                            Machines your apps run on.
                        </p>
                    </div>
                    {can.create && servers.length > 0 ? (
                        <Button asChild>
                            <Link href="/servers/create">Add server</Link>
                        </Button>
                    ) : null}
                </div>

                {servers.length === 0 ? (
                    <EmptyState
                        title="Connect your first server"
                        description="Create a managed server, use your own provider account or connect a server you already have."
                        action={
                            can.create ? (
                                <Button asChild>
                                    <Link href="/servers/create">
                                        Add server
                                    </Link>
                                </Button>
                            ) : undefined
                        }
                    />
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[640px] border-y bg-card text-left">
                            <thead className="text-muted-foreground">
                                <tr className="border-b">
                                    <th className="px-3 py-2 font-medium">
                                        Name
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Status
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Where
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        IP address
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {servers.map((server) => (
                                    <tr
                                        key={server.ulid}
                                        className="border-b last:border-0 hover:bg-accent/50"
                                    >
                                        <td className="px-3 py-2.5">
                                            <Link
                                                href={`/servers/${server.ulid}`}
                                                className="font-medium hover:underline"
                                            >
                                                {server.name}
                                            </Link>
                                            <div className="text-xs text-muted-foreground">
                                                {server.modeLabel}
                                            </div>
                                        </td>
                                        <td className="px-3 py-2.5">
                                            <ServerStatusDot
                                                status={server.status}
                                                label={server.statusLabel}
                                            />
                                        </td>
                                        <td className="px-3 py-2.5 text-muted-foreground">
                                            {server.provider
                                                ? `${server.provider} · ${server.region}`
                                                : 'Your server'}
                                        </td>
                                        <td className="px-3 py-2.5 font-mono text-xs">
                                            {server.ipv4 ?? '—'}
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

ServersIndex.layout = {
    breadcrumbs: [{ title: 'Servers', href: '/servers' }],
};
