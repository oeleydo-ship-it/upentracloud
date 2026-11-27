import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { EmptyState } from '@/components/upentra/empty-state';
import { Pager } from '@/components/upentra/pager';

type AuditRow = {
    id: number;
    action: string;
    actor: { name: string; email: string } | null;
    subjectType: string | null;
    subjectId: number | null;
    ip: string | null;
    createdAt: string;
};

type PageMeta = {
    page: number;
    lastPage: number;
    total: number;
};

export default function TeamAuditLogs({
    team,
    logs,
    filters,
}: {
    team: { ulid: string; name: string };
    logs: { data: AuditRow[]; meta: PageMeta };
    filters: { q: string | null };
}) {
    const [q, setQ] = useState(filters.q ?? '');
    const base = `/teams/${team.ulid}`;

    const search = (e: React.FormEvent) => {
        e.preventDefault();
        router.get(
            `${base}/audit-logs`,
            q.trim() ? { q: q.trim() } : {},
            { preserveState: true },
        );
    };

    return (
        <>
            <Head title={`${team.name} · Activity log`} />
            <div className="flex flex-1 flex-col gap-6 p-6 lg:p-8">
                <div>
                    <Link
                        href={`${base}/settings`}
                        className="text-sm text-muted-foreground hover:text-foreground hover:underline"
                    >
                        ← Back to team settings
                    </Link>
                    <h1 className="mt-2 text-3xl font-semibold tracking-tight">
                        Activity log
                    </h1>
                    <p className="mt-1 text-muted-foreground">
                        Audit trail of changes made in {team.name}.
                    </p>
                </div>

                <form
                    onSubmit={search}
                    className="flex max-w-md items-center gap-2"
                >
                    <Input
                        value={q}
                        onChange={(e) => setQ(e.target.value)}
                        placeholder="Filter by action or member…"
                        aria-label="Filter activity log"
                    />
                    <Button type="submit" variant="outline">
                        Filter
                    </Button>
                </form>

                {logs.data.length === 0 ? (
                    <EmptyState
                        title="No activity recorded"
                        description="Actions taken by team members will appear here."
                    />
                ) : (
                    <div className="max-w-5xl space-y-4">
                        <div className="overflow-x-auto rounded-lg border bg-card">
                            <table className="w-full text-sm">
                                <thead className="text-left text-xs text-muted-foreground">
                                    <tr className="border-b">
                                        <th className="px-4 py-2 font-medium">
                                            Action
                                        </th>
                                        <th className="px-4 py-2 font-medium">
                                            Member
                                        </th>
                                        <th className="px-4 py-2 font-medium">
                                            Subject
                                        </th>
                                        <th className="px-4 py-2 font-medium">
                                            IP
                                        </th>
                                        <th className="px-4 py-2 font-medium">
                                            When
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {logs.data.map((row) => (
                                        <tr key={row.id}>
                                            <td className="px-4 py-2 font-mono text-xs font-medium">
                                                {row.action}
                                            </td>
                                            <td className="px-4 py-2">
                                                {row.actor ? (
                                                    <span>
                                                        {row.actor.name}{' '}
                                                        <span className="text-xs text-muted-foreground">
                                                            ({row.actor.email})
                                                        </span>
                                                    </span>
                                                ) : (
                                                    <span className="text-muted-foreground">
                                                        System
                                                    </span>
                                                )}
                                            </td>
                                            <td className="px-4 py-2 text-xs text-muted-foreground">
                                                {row.subjectType
                                                    ? `${row.subjectType} #${row.subjectId}`
                                                    : '—'}
                                            </td>
                                            <td className="px-4 py-2 font-mono text-xs text-muted-foreground">
                                                {row.ip ?? '—'}
                                            </td>
                                            <td className="px-4 py-2 text-xs text-muted-foreground">
                                                {new Date(
                                                    row.createdAt,
                                                ).toLocaleString()}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                        <Pager meta={logs.meta} />
                    </div>
                )}
            </div>
        </>
    );
}
