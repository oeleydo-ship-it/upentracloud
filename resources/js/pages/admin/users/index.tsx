import { Head, Link } from '@inertiajs/react';
import { Badge } from '@/components/ui/badge';
import {
    AdminFilters,
    AdminTable,
    Cell,
    EmptyRow,
    formatDate,
    Row,
} from '@/components/upentra/admin-table';
import { Pager } from '@/components/upentra/pager';
import type { Paged } from '@/components/upentra/pager';

type UserRow = {
    ulid: string;
    name: string;
    email: string;
    verified: boolean;
    twoFactor: boolean;
    superAdmin: boolean;
    suspended: boolean;
    teams: number;
    createdAt: string | null;
};

export default function AdminUsers({
    users,
    filters,
}: {
    users: Paged<UserRow>;
    filters: { q: string | null };
}) {
    return (
        <>
            <Head title="Users" />
            <div className="flex flex-1 flex-col gap-5 p-6 lg:p-8">
                <div>
                    <h1 className="text-3xl font-semibold tracking-tight">
                        Users
                    </h1>
                    <p className="mt-1 text-muted-foreground">
                        {users.meta.total.toLocaleString()} accounts on the
                        platform, newest first.
                    </p>
                </div>
                <AdminFilters filters={filters} placeholder="Name or email" />
                <AdminTable
                    columns={['Name', 'Teams', 'Two-factor', 'Joined', '']}
                >
                    {users.data.length === 0 ? (
                        <EmptyRow columns={5}>
                            No users match &ldquo;{filters.q}&rdquo;.
                        </EmptyRow>
                    ) : (
                        users.data.map((user) => (
                            <Row key={user.ulid}>
                                <Cell>
                                    <Link
                                        href={`/admin/users/${user.ulid}`}
                                        className="font-medium hover:underline"
                                    >
                                        {user.name}
                                    </Link>
                                    <div className="text-xs text-muted-foreground">
                                        {user.email}
                                        {user.verified ? '' : ' (unverified)'}
                                    </div>
                                </Cell>
                                <Cell className="tabular-nums">
                                    {user.teams}
                                </Cell>
                                <Cell className="text-muted-foreground">
                                    {user.twoFactor ? 'On' : 'Off'}
                                </Cell>
                                <Cell className="text-muted-foreground">
                                    {formatDate(user.createdAt)}
                                </Cell>
                                <Cell>
                                    <div className="flex gap-1">
                                        {user.suspended ? (
                                            <Badge variant="destructive">
                                                Suspended
                                            </Badge>
                                        ) : null}
                                        {user.superAdmin ? (
                                            <Badge variant="secondary">
                                                Super admin
                                            </Badge>
                                        ) : null}
                                    </div>
                                </Cell>
                            </Row>
                        ))
                    )}
                </AdminTable>
                <Pager meta={users.meta} />
            </div>
        </>
    );
}

AdminUsers.layout = {
    breadcrumbs: [
        { title: 'Super admin', href: '/admin' },
        { title: 'Users', href: '/admin/users' },
    ],
};
