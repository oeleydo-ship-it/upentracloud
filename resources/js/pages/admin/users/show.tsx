import { Head, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import {
    AdminTable,
    Cell,
    EmptyRow,
    formatDate,
    formatDateTime,
    Row,
} from '@/components/upentra/admin-table';

type AdminUser = {
    ulid: string;
    name: string;
    email: string;
    verified: boolean;
    twoFactor: boolean;
    superAdmin: boolean;
    suspended: boolean;
    suspendedAt: string | null;
    suspensionReason: string | null;
    createdAt: string | null;
    teams: {
        ulid: string;
        name: string;
        role: string | null;
        owner: boolean;
        servers: number;
        plan: string;
    }[];
    securityEvents: { type: string; ip: string | null; at: string }[];
};

function SuspendForm({ user }: { user: AdminUser }) {
    const form = useForm({ reason: '' });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(`/admin/users/${user.ulid}/suspend`, {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    };

    return (
        <form
            onSubmit={submit}
            className="flex max-w-xl flex-col gap-3 rounded-lg border p-5"
        >
            <div>
                <h2 className="font-semibold">Suspend account</h2>
                <p className="mt-1 text-sm text-muted-foreground">
                    {user.name} won&apos;t be able to sign in, and their API
                    tokens are revoked. Their teams, servers and billing keep
                    running.
                </p>
            </div>
            <div className="flex flex-col gap-1.5">
                <Label htmlFor="reason">Reason (kept in the audit log)</Label>
                <textarea
                    id="reason"
                    value={form.data.reason}
                    onChange={(e) => form.setData('reason', e.target.value)}
                    maxLength={500}
                    rows={3}
                    required
                    className="rounded-md border bg-transparent px-3 py-2 text-sm shadow-xs focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none"
                />
                <InputError message={form.errors.reason} />
                <InputError
                    message={(form.errors as Record<string, string>).user}
                />
            </div>
            <div>
                <Button
                    type="submit"
                    variant="destructive"
                    disabled={form.processing}
                >
                    Suspend account
                </Button>
            </div>
        </form>
    );
}

function UnsuspendForm({ user }: { user: AdminUser }) {
    const form = useForm({});

    return (
        <div className="flex max-w-xl flex-col gap-3 rounded-lg border border-destructive/40 bg-destructive/5 p-5">
            <div>
                <h2 className="font-semibold">
                    Suspended {formatDate(user.suspendedAt)}
                </h2>
                <p className="mt-1 text-sm whitespace-pre-line">
                    {user.suspensionReason}
                </p>
            </div>
            <div>
                <Button
                    variant="outline"
                    disabled={form.processing}
                    onClick={() =>
                        form.post(`/admin/users/${user.ulid}/unsuspend`, {
                            preserveScroll: true,
                        })
                    }
                >
                    Unsuspend
                </Button>
            </div>
        </div>
    );
}

export default function AdminUserShow({
    user,
    canSuspend,
}: {
    user: AdminUser;
    canSuspend: boolean;
}) {
    return (
        <>
            <Head title={user.name} />
            <div className="flex flex-1 flex-col gap-6 p-6 lg:p-8">
                <div>
                    <div className="flex flex-wrap items-center gap-2">
                        <h1 className="text-3xl font-semibold tracking-tight">
                            {user.name}
                        </h1>
                        {user.suspended ? (
                            <Badge variant="destructive">Suspended</Badge>
                        ) : null}
                        {user.superAdmin ? (
                            <Badge variant="secondary">Super admin</Badge>
                        ) : null}
                    </div>
                    <p className="mt-1 text-muted-foreground">
                        {user.email}
                        {user.verified ? '' : ' (unverified)'}. Joined{' '}
                        {formatDate(user.createdAt)}. Two-factor{' '}
                        {user.twoFactor ? 'on' : 'off'}.
                    </p>
                </div>

                <section className="flex flex-col gap-2">
                    <h2 className="text-lg font-semibold">Teams</h2>
                    <AdminTable
                        columns={['Team', 'Role', 'Plan', 'Servers']}
                        minWidth={560}
                    >
                        {user.teams.length === 0 ? (
                            <EmptyRow columns={4}>
                                Not a member of any team.
                            </EmptyRow>
                        ) : (
                            user.teams.map((team) => (
                                <Row key={team.ulid}>
                                    <Cell className="font-medium">
                                        {team.name}
                                    </Cell>
                                    <Cell className="text-muted-foreground capitalize">
                                        {team.role}
                                    </Cell>
                                    <Cell>{team.plan}</Cell>
                                    <Cell className="tabular-nums">
                                        {team.servers}
                                    </Cell>
                                </Row>
                            ))
                        )}
                    </AdminTable>
                </section>

                <section className="flex flex-col gap-2">
                    <h2 className="text-lg font-semibold">
                        Recent security events
                    </h2>
                    <AdminTable
                        columns={['Event', 'IP address', 'When']}
                        minWidth={480}
                    >
                        {user.securityEvents.length === 0 ? (
                            <EmptyRow columns={3}>
                                No sign-ins or security changes recorded yet.
                            </EmptyRow>
                        ) : (
                            user.securityEvents.map((event, i) => (
                                <Row key={`${event.at}-${i}`}>
                                    <Cell className="font-mono text-xs">
                                        {event.type}
                                    </Cell>
                                    <Cell className="font-mono text-xs">
                                        {event.ip ?? '—'}
                                    </Cell>
                                    <Cell className="text-muted-foreground">
                                        {formatDateTime(event.at)}
                                    </Cell>
                                </Row>
                            ))
                        )}
                    </AdminTable>
                </section>

                {user.suspended ? (
                    <UnsuspendForm user={user} />
                ) : canSuspend ? (
                    <SuspendForm user={user} />
                ) : null}
            </div>
        </>
    );
}

AdminUserShow.layout = {
    breadcrumbs: [
        { title: 'Super admin', href: '/admin' },
        { title: 'Users', href: '/admin/users' },
    ],
};
