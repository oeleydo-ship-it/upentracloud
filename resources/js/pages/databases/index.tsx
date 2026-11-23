import { Head, Link } from '@inertiajs/react';
import { EmptyState } from '@/components/upentra/empty-state';
import type { TeamDatabaseRow } from '@/types/operate';

export default function DatabasesIndex({
    databases,
}: {
    databases: TeamDatabaseRow[];
}) {
    return (
        <>
            <Head title="Databases" />
            <div className="flex flex-1 flex-col gap-6 p-6 lg:p-8">
                <div>
                    <h1 className="text-3xl font-semibold tracking-tight">
                        Databases
                    </h1>
                    <p className="mt-1 text-muted-foreground">
                        Every MySQL and PostgreSQL database on your servers.
                        Manage them from each server's Databases tab.
                    </p>
                </div>

                {databases.length === 0 ? (
                    <EmptyState
                        title="No databases yet"
                        description="Open a server and use its Databases tab to create a database and a user for your app."
                    />
                ) : (
                    <div className="max-w-5xl overflow-x-auto rounded-lg border bg-card">
                        <table className="w-full text-sm">
                            <thead className="text-left text-xs text-muted-foreground">
                                <tr className="border-b">
                                    <th
                                        scope="col"
                                        className="px-4 py-2 font-medium"
                                    >
                                        Database
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-4 py-2 font-medium"
                                    >
                                        Engine
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-4 py-2 font-medium"
                                    >
                                        Server
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-4 py-2 font-medium"
                                    >
                                        Connect
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-4 py-2 font-medium"
                                    >
                                        Users
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {databases.map((db) => (
                                    <tr key={db.ulid}>
                                        <td className="px-4 py-2 font-mono font-medium">
                                            {db.name}
                                        </td>
                                        <td className="px-4 py-2">
                                            {db.engineLabel}
                                        </td>
                                        <td className="px-4 py-2">
                                            <Link
                                                href={`/servers/${db.serverUlid}?tab=databases`}
                                                className="hover:underline"
                                            >
                                                {db.serverName}
                                            </Link>
                                        </td>
                                        <td className="px-4 py-2 font-mono text-xs">{`${db.host}:${db.port}`}</td>
                                        <td className="px-4 py-2 text-muted-foreground">
                                            {db.users.length > 0
                                                ? db.users.join(', ')
                                                : 'None'}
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
