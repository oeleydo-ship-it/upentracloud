import { Form, Head, Link, router, usePage } from '@inertiajs/react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { TeamRole } from '@/types';

type Member = {
    ulid: string;
    name: string;
    email: string;
    role: TeamRole;
    isYou: boolean;
};

type Invitation = {
    ulid: string;
    email: string;
    role: TeamRole;
    expiresAt: string;
    expired: boolean;
};

type Props = {
    team: { ulid: string; name: string; personal: boolean };
    members: Member[];
    invitations: Invitation[];
    roles: TeamRole[];
    can: { manageMembers: boolean; deleteTeam: boolean; makeOwners: boolean };
};

const roleHelp: Record<TeamRole, string> = {
    owner: 'Everything, including billing and deleting the team',
    admin: 'Manage members, providers and servers',
    developer: 'Create apps, deploy, manage domains and databases',
    viewer: 'Read-only access',
};

export default function TeamSettings({
    team,
    members,
    invitations,
    roles,
    can,
}: Props) {
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const base = `/teams/${team.ulid}`;
    const you = members.find((member) => member.isYou);
    const roleOptions: TeamRole[] = can.makeOwners
        ? ['owner', ...roles]
        : roles;

    const changeRole = (member: Member, role: string) =>
        router.put(
            `${base}/members/${member.ulid}`,
            { role },
            { preserveScroll: true },
        );

    const remove = (member: Member) => {
        const question = member.isYou
            ? `Leave ${team.name}? You'll lose access to its servers and apps.`
            : `Remove ${member.name} from ${team.name}?`;

        if (confirm(question)) {
            router.delete(`${base}/members/${member.ulid}`, {
                preserveScroll: true,
            });
        }
    };

    return (
        <>
            <Head title={`${team.name} settings`} />
            <div className="flex flex-1 flex-col gap-10 p-6 lg:p-8">
                <div>
                    <h1 className="text-3xl font-semibold tracking-tight">
                        {team.name}
                    </h1>
                    <p className="mt-1 text-muted-foreground">
                        {team.personal
                            ? 'Your personal team. Invite people here to work on your own projects together.'
                            : 'Members and invitations for this team.'}
                    </p>
                    <p className="mt-2 flex gap-4">
                        <Link
                            href={`${base}/providers`}
                            className="text-signal underline-offset-4 hover:underline"
                        >
                            Cloud providers
                        </Link>
                        <Link
                            href={`${base}/notifications`}
                            className="text-signal underline-offset-4 hover:underline"
                        >
                            Email notifications
                        </Link>
                        {can.manageMembers ? (
                            <>
                                <Link
                                    href={`${base}/audit-logs`}
                                    className="text-signal underline-offset-4 hover:underline"
                                >
                                    Activity log
                                </Link>
                                <Link
                                    href={`${base}/ip-restrictions`}
                                    className="text-signal underline-offset-4 hover:underline"
                                >
                                    IP allowlist
                                </Link>
                            </>
                        ) : null}
                    </p>
                </div>

                <section
                    aria-labelledby="members"
                    className="max-w-4xl space-y-3"
                >
                    <h2 id="members" className="text-xl font-semibold">
                        Members
                    </h2>
                    {errors.member ? (
                        <InputError message={errors.member} />
                    ) : null}
                    <table className="w-full border-y bg-card text-left">
                        <thead className="text-muted-foreground">
                            <tr className="border-b">
                                <th className="px-3 py-2 font-medium">Name</th>
                                <th className="px-3 py-2 font-medium">Role</th>
                                <th className="px-3 py-2">
                                    <span className="sr-only">Actions</span>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {members.map((member) => {
                                const editable =
                                    can.manageMembers &&
                                    (member.role !== 'owner' || can.makeOwners);

                                return (
                                    <tr
                                        key={member.ulid}
                                        className="border-b last:border-0"
                                    >
                                        <td className="px-3 py-2.5">
                                            <div className="font-medium">
                                                {member.name}
                                                {member.isYou ? (
                                                    <span className="ml-2 text-xs font-normal text-muted-foreground">
                                                        You
                                                    </span>
                                                ) : null}
                                            </div>
                                            <div className="text-xs text-muted-foreground">
                                                {member.email}
                                            </div>
                                        </td>
                                        <td className="px-3 py-2.5">
                                            {editable ? (
                                                <select
                                                    aria-label={`Role for ${member.name}`}
                                                    defaultValue={member.role}
                                                    onChange={(event) =>
                                                        changeRole(
                                                            member,
                                                            event.target.value,
                                                        )
                                                    }
                                                    className="h-8 rounded-md border border-input bg-card px-2 capitalize"
                                                >
                                                    {roleOptions.map((role) => (
                                                        <option
                                                            key={role}
                                                            value={role}
                                                        >
                                                            {role
                                                                .charAt(0)
                                                                .toUpperCase() +
                                                                role.slice(1)}
                                                        </option>
                                                    ))}
                                                </select>
                                            ) : (
                                                <span
                                                    className="capitalize"
                                                    title={
                                                        roleHelp[member.role]
                                                    }
                                                >
                                                    {member.role}
                                                </span>
                                            )}
                                        </td>
                                        <td className="px-3 py-2.5 text-right">
                                            {member.isYou &&
                                            !(
                                                team.personal &&
                                                member.role === 'owner'
                                            ) ? (
                                                <Button
                                                    variant="ghost"
                                                    size="sm"
                                                    onClick={() =>
                                                        remove(member)
                                                    }
                                                >
                                                    Leave team
                                                </Button>
                                            ) : null}
                                            {!member.isYou && editable ? (
                                                <Button
                                                    variant="ghost"
                                                    size="sm"
                                                    className="text-destructive"
                                                    onClick={() =>
                                                        remove(member)
                                                    }
                                                >
                                                    Remove
                                                </Button>
                                            ) : null}
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                    {you ? (
                        <p className="text-xs text-muted-foreground">
                            Your role:{' '}
                            <span className="capitalize">{you.role}</span>.{' '}
                            {roleHelp[you.role]}.
                        </p>
                    ) : null}
                </section>

                {can.manageMembers ? (
                    <section
                        aria-labelledby="invite"
                        className="max-w-4xl space-y-4"
                    >
                        <h2 id="invite" className="text-xl font-semibold">
                            Invite someone
                        </h2>
                        <Form
                            action={`${base}/invitations`}
                            method="post"
                            resetOnSuccess
                            options={{ preserveScroll: true }}
                            className="flex flex-col gap-4 rounded-lg border bg-card p-5 sm:flex-row sm:items-end"
                        >
                            {({ processing, errors: formErrors }) => (
                                <>
                                    <div className="grid flex-1 gap-2">
                                        <Label htmlFor="invite-email">
                                            Email address
                                        </Label>
                                        <Input
                                            id="invite-email"
                                            name="email"
                                            type="email"
                                            required
                                            placeholder="teammate@example.com"
                                        />
                                        <InputError
                                            message={formErrors.email}
                                        />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label htmlFor="invite-role">
                                            Role
                                        </Label>
                                        <select
                                            id="invite-role"
                                            name="role"
                                            defaultValue="developer"
                                            className="h-9 rounded-md border border-input bg-card px-2"
                                        >
                                            {roles.map((role) => (
                                                <option key={role} value={role}>
                                                    {role
                                                        .charAt(0)
                                                        .toUpperCase() +
                                                        role.slice(1)}
                                                </option>
                                            ))}
                                        </select>
                                        <InputError message={formErrors.role} />
                                    </div>
                                    <Button disabled={processing}>
                                        Send invitation
                                    </Button>
                                </>
                            )}
                        </Form>

                        {invitations.length > 0 ? (
                            <table className="w-full border-y bg-card text-left">
                                <caption className="mb-2 text-left font-medium">
                                    Pending invitations
                                </caption>
                                <thead className="text-muted-foreground">
                                    <tr className="border-b">
                                        <th className="px-3 py-2 font-medium">
                                            Email
                                        </th>
                                        <th className="px-3 py-2 font-medium">
                                            Role
                                        </th>
                                        <th className="px-3 py-2 font-medium">
                                            Expires
                                        </th>
                                        <th className="px-3 py-2">
                                            <span className="sr-only">
                                                Actions
                                            </span>
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {invitations.map((invitation) => (
                                        <tr
                                            key={invitation.ulid}
                                            className="border-b last:border-0"
                                        >
                                            <td className="px-3 py-2.5">
                                                {invitation.email}
                                            </td>
                                            <td className="px-3 py-2.5 capitalize">
                                                {invitation.role}
                                            </td>
                                            <td className="px-3 py-2.5 text-muted-foreground">
                                                {invitation.expired
                                                    ? 'Expired'
                                                    : new Date(
                                                          invitation.expiresAt,
                                                      ).toLocaleDateString()}
                                            </td>
                                            <td className="px-3 py-2.5 text-right">
                                                <Button
                                                    variant="ghost"
                                                    size="sm"
                                                    onClick={() =>
                                                        router.delete(
                                                            `${base}/invitations/${invitation.ulid}`,
                                                            {
                                                                preserveScroll: true,
                                                            },
                                                        )
                                                    }
                                                >
                                                    Cancel invitation
                                                </Button>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        ) : null}
                    </section>
                ) : null}

                {can.deleteTeam ? (
                    <section
                        aria-labelledby="delete-team"
                        className="max-w-4xl space-y-3 rounded-lg border border-destructive/40 bg-card p-5"
                    >
                        <h2
                            id="delete-team"
                            className="text-base font-semibold"
                        >
                            Delete team
                        </h2>
                        <p className="text-muted-foreground">
                            Deleting {team.name} removes it for every member.
                            This can't be undone.
                        </p>
                        <Button
                            variant="destructive"
                            onClick={() => {
                                if (
                                    confirm(
                                        `Delete ${team.name} for everyone? This can't be undone.`,
                                    )
                                ) {
                                    router.delete(base);
                                }
                            }}
                        >
                            Delete team
                        </Button>
                    </section>
                ) : null}
            </div>
        </>
    );
}
