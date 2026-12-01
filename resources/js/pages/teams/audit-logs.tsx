import { Head, router } from '@inertiajs/react';
import { Download } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { TeamSettingsTabs } from '@/components/upentra/team-settings-tabs';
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

type Filters = {
    q: string | null;
    action?: string | null;
    member?: number | null;
    from?: string | null;
    to?: string | null;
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
    actionGroups = [],
    members = [],
}: {
    team: { ulid: string; name: string };
    logs: { data: AuditRow[]; meta: PageMeta };
    filters: Filters;
    actionGroups?: string[];
    members?: Array<{ id: number; name: string }>;
}) {
    const [form, setForm] = useState({
        q: filters.q ?? '',
        action: filters.action ?? '',
        member:
            filters.member !== null && filters.member !== undefined
                ? String(filters.member)
                : '',
        from: filters.from ?? '',
        to: filters.to ?? '',
    });
    const base = `/teams/${team.ulid}`;
    const query = Object.fromEntries(
        Object.entries(form)
            .map(([k, v]) => [k, v.trim()])
            .filter(([, v]) => v !== ''),
    );
    const exportHref = `${base}/audit-logs/export?${new URLSearchParams(
        Object.fromEntries(
            Object.entries({
                q: filters.q ?? '',
                action: filters.action ?? '',
                member:
                    filters.member !== null && filters.member !== undefined
                        ? String(filters.member)
                        : '',
                from: filters.from ?? '',
                to: filters.to ?? '',
            }).filter(([, v]) => v !== ''),
        ),
    ).toString()}`;

    const search = (e: React.FormEvent) => {
        e.preventDefault();
        router.get(`${base}/audit-logs`, query, { preserveState: true });
    };

    const set =
        (key: keyof typeof form) =>
        (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) =>
            setForm({ ...form, [key]: e.target.value });

    return (
        <>
            <Head title={`${team.name} · Activity log`} />
            <div className="mx-auto flex w-full max-w-6xl flex-1 flex-col gap-6 p-6 lg:p-8">
                <TeamSettingsTabs team={team} active="activity" />
                <div>
                    <h2 className="text-lg font-semibold">Activity log</h2>
                    <p className="mt-1 text-sm text-muted-foreground">
                        Audit trail of changes made in {team.name}.
                    </p>
                </div>

                <form
                    onSubmit={search}
                    className="flex flex-wrap items-end gap-2"
                >
                    <label className="flex flex-col gap-1 text-xs text-muted-foreground">
                        Search
                        <Input
                            value={form.q}
                            onChange={set('q')}
                            placeholder="Action, name or email"
                            aria-label="Filter activity log"
                            className="h-9 w-56"
                        />
                    </label>
                    <label className="flex flex-col gap-1 text-xs text-muted-foreground">
                        Area
                        <select
                            value={form.action}
                            onChange={set('action')}
                            className="h-9 rounded-md border border-input bg-background px-2 text-sm text-foreground"
                        >
                            <option value="">All</option>
                            {[
                                ...new Set([
                                    ...actionGroups,
                                    ...(filters.action ? [filters.action] : []),
                                ]),
                            ].map((g) => (
                                <option key={g} value={g}>
                                    {g}
                                </option>
                            ))}
                        </select>
                    </label>
                    <label className="flex flex-col gap-1 text-xs text-muted-foreground">
                        Member
                        <select
                            value={form.member}
                            onChange={set('member')}
                            className="h-9 rounded-md border border-input bg-background px-2 text-sm text-foreground"
                        >
                            <option value="">Anyone</option>
                            {members.map((m) => (
                                <option key={m.id} value={m.id}>
                                    {m.name}
                                </option>
                            ))}
                        </select>
                    </label>
                    <label className="flex flex-col gap-1 text-xs text-muted-foreground">
                        From
                        <Input
                            type="date"
                            value={form.from}
                            onChange={set('from')}
                            className="h-9"
                        />
                    </label>
                    <label className="flex flex-col gap-1 text-xs text-muted-foreground">
                        To
                        <Input
                            type="date"
                            value={form.to}
                            onChange={set('to')}
                            className="h-9"
                        />
                    </label>
                    <Button type="submit" variant="outline">
                        Filter
                    </Button>
                    <Button variant="outline" asChild>
                        <a href={exportHref}>
                            <Download className="mr-1.5 size-4" />
                            Export CSV
                        </a>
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
