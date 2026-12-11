import { Form, Head, Link, router, usePage } from '@inertiajs/react';
import {
    Activity,
    AppWindow,
    Check,
    Copy,
    Database,
    Fingerprint,
    KeyRound,
    SquareTerminal,
    type LucideIcon,
    MailPlus,
    Pencil,
    RefreshCw,
    Search,
    Server as ServerIcon,
    ShieldCheck,
    Trash2,
    TriangleAlert,
    UserMinus,
    Users,
} from 'lucide-react';
import type { FormEvent, ReactNode } from 'react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    MemberAccessDialog,
    type PermissionOption,
    type TeamAppOption,
} from '@/components/upentra/member-access-dialog';
import { TeamSettingsTabs } from '@/components/upentra/team-settings-tabs';
import { useClipboard } from '@/hooks/use-clipboard';
import { cn } from '@/lib/utils';
import type { TeamRole } from '@/types';

type Member = {
    ulid: string;
    name: string;
    email: string;
    role: TeamRole;
    isYou: boolean;
    customPermissions: string[] | null;
    effectivePermissions: string[];
    restrictToAssignedSites: boolean;
    assignedAppUlids: string[];
};

type Invitation = {
    ulid: string;
    email: string;
    role: TeamRole;
    expiresAt: string;
    expired: boolean;
    acceptUrl?: string;
};

type TeamStats = {
    serversCount: number;
    appsCount: number;
    databasesCount: number;
    monthlySpend: string;
    planName: string;
    memberQuota: {
        used: number;
        limit: number | null;
        reached: boolean;
        plan: string;
    };
};

type ActivityRow = {
    id: number;
    action: string;
    actor: string;
    createdAt: string | null;
};

type Props = {
    team: {
        ulid: string;
        name: string;
        personal: boolean;
        requireTwoFactor?: boolean;
        webTerminalEnabled?: boolean;
        createdAt?: string | null;
    };
    youHaveSecondFactor?: boolean;
    stats?: TeamStats;
    recentActivity?: ActivityRow[];
    members: Member[];
    teamApps?: TeamAppOption[];
    availablePermissions?: PermissionOption[];
    rolePermissions?: Record<string, string[]>;
    invitations: Invitation[];
    roles: TeamRole[];
    can: {
        manageMembers: boolean;
        updateTeam?: boolean;
        manageBilling?: boolean;
        manageProviders?: boolean;
        deleteTeam: boolean;
        makeOwners: boolean;
    };
};

const roleHelp: Record<TeamRole, string> = {
    owner: 'Full control, including billing, plans, and deleting the team.',
    admin: 'Manage members, cloud providers, IP allowlist, and servers.',
    developer: 'Create apps, deploy, manage domains, and manage databases.',
    operator:
        'Deploy, reboot and power servers, restart services and workers, and handle alerts. Cannot change settings.',
    viewer: 'Read-only access to servers, apps, and logs.',
};

const roleBadgeClass: Record<TeamRole, string> = {
    owner: 'bg-primary/15 text-primary border-primary/30',
    admin: 'bg-emerald-500/15 text-emerald-700 border-emerald-500/30 dark:text-emerald-400',
    developer:
        'bg-amber-500/15 text-amber-700 border-amber-500/30 dark:text-amber-400',
    operator: 'bg-sky-500/15 text-sky-700 border-sky-500/30 dark:text-sky-400',
    viewer: 'bg-muted text-muted-foreground border-border',
};

const capitalize = (s: string) => s.charAt(0).toUpperCase() + s.slice(1);

function initials(name: string): string {
    return name
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((p) => p[0]?.toUpperCase() ?? '')
        .join('');
}

/** A settings row: title and description on the left, content on the right. */
function SettingsRow({
    id,
    title,
    description,
    children,
}: {
    id: string;
    title: string;
    description: ReactNode;
    children: ReactNode;
}) {
    return (
        <section
            aria-labelledby={id}
            className="grid gap-4 border-t pt-8 lg:grid-cols-[280px_1fr] lg:gap-10"
        >
            <div>
                <h2 id={id} className="text-base font-semibold">
                    {title}
                </h2>
                <p className="mt-1 text-sm text-muted-foreground">
                    {description}
                </p>
            </div>
            <div className="min-w-0">{children}</div>
        </section>
    );
}

function StatCard({
    icon: Icon,
    label,
    value,
    hint,
    href,
}: {
    icon: LucideIcon;
    label: string;
    value: ReactNode;
    hint: ReactNode;
    href?: string;
}) {
    const body = (
        <>
            <span className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary">
                <Icon className="size-4" />
            </span>
            <div className="min-w-0">
                <p className="text-xs text-muted-foreground">{label}</p>
                <p className="mt-0.5 flex items-baseline gap-1.5">
                    <span className="text-xl font-semibold tabular-nums">
                        {value}
                    </span>
                    <span className="truncate text-xs text-muted-foreground">
                        {hint}
                    </span>
                </p>
            </div>
        </>
    );
    const className =
        'flex items-center gap-3 rounded-xl border bg-card p-4 transition-colors';

    return href ? (
        <Link href={href} className={cn(className, 'hover:border-primary/40')}>
            {body}
        </Link>
    ) : (
        <div className={className}>{body}</div>
    );
}

export default function TeamSettings({
    team,
    stats,
    recentActivity = [],
    members,
    teamApps = [],
    availablePermissions = [],
    rolePermissions = {},
    invitations,
    roles,
    can,
    youHaveSecondFactor = false,
}: Props) {
    const page = usePage();
    const errors = page.props.errors as Record<string, string | undefined>;
    const tab =
        new URLSearchParams(page.url.split('?')[1] ?? '').get('tab') ===
        'members'
            ? 'members'
            : 'general';
    const base = `/teams/${team.ulid}`;
    const you = members.find((member) => member.isYou);
    const roleOptions: TeamRole[] = can.makeOwners
        ? ['owner', ...roles]
        : roles;

    const [copied, copy] = useClipboard();
    const [memberQuery, setMemberQuery] = useState('');
    const [teamName, setTeamName] = useState(team.name);
    const [renaming, setRenaming] = useState(false);
    const [savingTwoFactor, setSavingTwoFactor] = useState(false);

    const setRequireTwoFactor = (required: boolean) => {
        setSavingTwoFactor(true);
        router.put(
            `${base}/two-factor`,
            { required },
            {
                preserveScroll: true,
                onFinish: () => setSavingTwoFactor(false),
            },
        );
    };

    const [savingTerminal, setSavingTerminal] = useState(false);
    const webTerminalEnabled = team.webTerminalEnabled ?? true;

    const setWebTerminal = (enabled: boolean) => {
        setSavingTerminal(true);
        router.put(
            `${base}/web-terminal`,
            { enabled },
            {
                preserveScroll: true,
                onFinish: () => setSavingTerminal(false),
            },
        );
    };

    const [accessTarget, setAccessTarget] = useState<Member | null>(null);
    const [removeTarget, setRemoveTarget] = useState<Member | null>(null);
    const [deleteModalOpen, setDeleteModalOpen] = useState(false);
    const [deleteConfirm, setDeleteConfirm] = useState('');

    const filteredMembers = members.filter((m) => {
        const q = memberQuery.trim().toLowerCase();
        if (!q) {
            return true;
        }
        return (
            m.name.toLowerCase().includes(q) ||
            m.email.toLowerCase().includes(q) ||
            m.role.toLowerCase().includes(q)
        );
    });

    const changeRole = (member: Member, role: string) =>
        router.put(
            `${base}/members/${member.ulid}`,
            { role },
            { preserveScroll: true },
        );

    const submitRename = (e: FormEvent) => {
        e.preventDefault();
        if (!teamName.trim()) {
            return;
        }
        setRenaming(true);
        router.patch(
            base,
            { name: teamName.trim() },
            {
                preserveScroll: true,
                onFinish: () => setRenaming(false),
            },
        );
    };

    const confirmRemoveMember = () => {
        if (!removeTarget) {
            return;
        }
        router.delete(`${base}/members/${removeTarget.ulid}`, {
            preserveScroll: true,
            onSuccess: () => setRemoveTarget(null),
        });
    };

    const submitDeleteTeam = (e: FormEvent) => {
        e.preventDefault();
        if (deleteConfirm !== team.name) {
            return;
        }
        router.delete(base);
    };

    const badges = (
        <>
            <span className="rounded-full border bg-muted/50 px-2.5 py-0.5 text-xs font-medium text-muted-foreground">
                {team.personal ? 'Personal' : 'Team'}
            </span>
            {stats?.planName ? (
                <span className="rounded-full bg-primary/10 px-2.5 py-0.5 text-xs font-semibold text-primary">
                    {stats.planName} plan
                </span>
            ) : null}
            {you ? (
                <span
                    className={cn(
                        'rounded-full border px-2.5 py-0.5 text-xs font-medium capitalize',
                        roleBadgeClass[you.role],
                    )}
                >
                    {you.role}
                </span>
            ) : null}
        </>
    );

    return (
        <>
            <Head title={`${team.name} settings`} />
            <div className="mx-auto flex w-full max-w-6xl flex-1 flex-col gap-8 p-6 lg:p-8">
                <TeamSettingsTabs team={team} active={tab} badges={badges} />

                {tab === 'general' ? (
                    <>
                        {stats ? (
                            <section
                                aria-label="Overview"
                                className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4"
                            >
                                <StatCard
                                    icon={Users}
                                    label="Members"
                                    value={members.length}
                                    hint={
                                        stats.memberQuota.limit !== null
                                            ? `of ${stats.memberQuota.limit} seats`
                                            : 'unlimited seats'
                                    }
                                    href={`${base}/settings?tab=members`}
                                />
                                <StatCard
                                    icon={ServerIcon}
                                    label="Servers"
                                    value={stats.serversCount}
                                    hint={`$${stats.monthlySpend}/mo`}
                                    href="/servers"
                                />
                                <StatCard
                                    icon={AppWindow}
                                    label="Applications"
                                    value={stats.appsCount}
                                    hint="deployed"
                                    href="/apps"
                                />
                                <StatCard
                                    icon={Database}
                                    label="Databases"
                                    value={stats.databasesCount}
                                    hint="managed"
                                    href="/databases"
                                />
                            </section>
                        ) : null}

                        <SettingsRow
                            id="team-name"
                            title="Team name"
                            description="Shown in the project switcher and on invitations."
                        >
                            {can.updateTeam ? (
                                <form
                                    onSubmit={submitRename}
                                    className="overflow-hidden rounded-xl border bg-card"
                                >
                                    <div className="grid gap-1.5 p-5">
                                        <Label htmlFor="team-name-input">
                                            Name
                                        </Label>
                                        <Input
                                            id="team-name-input"
                                            value={teamName}
                                            onChange={(e) =>
                                                setTeamName(e.target.value)
                                            }
                                            maxLength={80}
                                            required
                                            className="max-w-md"
                                        />
                                        <InputError message={errors.name} />
                                    </div>
                                    <div className="flex items-center justify-end gap-3 border-t bg-muted/40 px-5 py-3">
                                        <Button
                                            type="submit"
                                            size="sm"
                                            disabled={
                                                renaming ||
                                                !teamName.trim() ||
                                                teamName.trim() === team.name
                                            }
                                        >
                                            <Pencil className="size-3.5" />
                                            {renaming ? 'Saving…' : 'Save name'}
                                        </Button>
                                    </div>
                                </form>
                            ) : (
                                <div className="rounded-xl border bg-card p-5 text-sm">
                                    {team.name}
                                    <p className="mt-1 text-xs text-muted-foreground">
                                        Your role can&apos;t rename this team.
                                    </p>
                                </div>
                            )}
                        </SettingsRow>

                        <SettingsRow
                            id="team-two-factor"
                            title="Two-factor authentication"
                            description="Require every member to sign in with two-factor codes or a passkey. Members without one are sent to set it up before they can use this team."
                        >
                            <div className="overflow-hidden rounded-xl border bg-card">
                                <div className="flex items-start gap-3 p-5">
                                    <KeyRound className="mt-0.5 size-4 shrink-0 text-muted-foreground" />
                                    <div className="min-w-0 flex-1 text-sm">
                                        <p className="font-medium">
                                            {team.requireTwoFactor
                                                ? 'Required for all members'
                                                : 'Optional'}
                                        </p>
                                        <p className="mt-1 text-xs text-muted-foreground">
                                            {team.requireTwoFactor
                                                ? 'Members without two-factor authentication or a passkey can only reach their account settings.'
                                                : 'Members choose for themselves in their security settings.'}
                                        </p>
                                        {!youHaveSecondFactor &&
                                        !team.requireTwoFactor &&
                                        can.updateTeam ? (
                                            <p className="mt-2 text-xs text-amber-700 dark:text-amber-400">
                                                Set up two-factor authentication
                                                or a passkey for your own
                                                account first, in{' '}
                                                <Link
                                                    href="/settings/security"
                                                    className="underline underline-offset-2"
                                                >
                                                    Security settings
                                                </Link>
                                                .
                                            </p>
                                        ) : null}
                                        <InputError
                                            message={errors.required}
                                            className="mt-2"
                                        />
                                    </div>
                                </div>
                                {can.updateTeam ? (
                                    <div className="flex items-center justify-end gap-3 border-t bg-muted/40 px-5 py-3">
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant={
                                                team.requireTwoFactor
                                                    ? 'outline'
                                                    : 'default'
                                            }
                                            disabled={
                                                savingTwoFactor ||
                                                (!team.requireTwoFactor &&
                                                    !youHaveSecondFactor)
                                            }
                                            onClick={() =>
                                                setRequireTwoFactor(
                                                    !team.requireTwoFactor,
                                                )
                                            }
                                        >
                                            {savingTwoFactor
                                                ? 'Saving…'
                                                : team.requireTwoFactor
                                                  ? 'Make optional'
                                                  : 'Require two-factor'}
                                        </Button>
                                    </div>
                                ) : null}
                            </div>
                        </SettingsRow>

                        <SettingsRow
                            id="team-web-terminal"
                            title="Web terminal"
                            description="Members with server access can open a root shell in the browser. Turn this off to allow SSH only. Cron jobs and workers still run the commands members set for them."
                        >
                            <div className="overflow-hidden rounded-xl border bg-card">
                                <div className="flex items-start gap-3 p-5">
                                    <SquareTerminal className="mt-0.5 size-4 shrink-0 text-muted-foreground" />
                                    <div className="min-w-0 flex-1 text-sm">
                                        <p className="font-medium">
                                            {webTerminalEnabled ? 'On' : 'Off'}
                                        </p>
                                        <p className="mt-1 text-xs text-muted-foreground">
                                            {webTerminalEnabled
                                                ? 'Terminals and one-off console commands work in the browser, after members confirm it’s them.'
                                                : 'Terminals and console commands are blocked in the browser. Members use SSH instead.'}
                                        </p>
                                    </div>
                                </div>
                                {can.updateTeam ? (
                                    <div className="flex items-center justify-end gap-3 border-t bg-muted/40 px-5 py-3">
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant={
                                                webTerminalEnabled
                                                    ? 'outline'
                                                    : 'default'
                                            }
                                            disabled={savingTerminal}
                                            onClick={() =>
                                                setWebTerminal(
                                                    !webTerminalEnabled,
                                                )
                                            }
                                        >
                                            {savingTerminal
                                                ? 'Saving…'
                                                : webTerminalEnabled
                                                  ? 'Turn off'
                                                  : 'Turn on'}
                                        </Button>
                                    </div>
                                ) : null}
                            </div>
                        </SettingsRow>

                        <SettingsRow
                            id="team-id"
                            title="Team ID"
                            description="Use this ID when calling the API."
                        >
                            <div className="flex items-center gap-3 rounded-xl border bg-card p-4">
                                <Fingerprint className="size-4 shrink-0 text-muted-foreground" />
                                <code className="min-w-0 flex-1 truncate font-mono text-sm">
                                    {team.ulid}
                                </code>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    onClick={() => copy(team.ulid)}
                                >
                                    {copied === team.ulid ? (
                                        <Check className="size-3.5 text-emerald-600" />
                                    ) : (
                                        <Copy className="size-3.5" />
                                    )}
                                    {copied === team.ulid ? 'Copied' : 'Copy'}
                                </Button>
                            </div>
                        </SettingsRow>

                        {recentActivity.length > 0 ? (
                            <SettingsRow
                                id="recent-activity"
                                title="Recent activity"
                                description={
                                    can.manageMembers ? (
                                        <Link
                                            href={`${base}/audit-logs`}
                                            className="font-medium text-primary hover:underline"
                                        >
                                            View the full activity log
                                        </Link>
                                    ) : (
                                        'The latest changes in this team.'
                                    )
                                }
                            >
                                <ul className="divide-y overflow-hidden rounded-xl border bg-card">
                                    {recentActivity.map((item) => (
                                        <li
                                            key={item.id}
                                            className="flex items-center gap-3 px-5 py-3"
                                        >
                                            <span className="flex size-8 shrink-0 items-center justify-center rounded-lg bg-muted">
                                                <Activity className="size-4 text-muted-foreground" />
                                            </span>
                                            <div className="min-w-0 flex-1">
                                                <p className="truncate font-mono text-sm font-medium">
                                                    {item.action}
                                                </p>
                                                <p className="text-xs text-muted-foreground">
                                                    by {item.actor}
                                                </p>
                                            </div>
                                            <span className="shrink-0 text-xs text-muted-foreground">
                                                {item.createdAt
                                                    ? new Date(
                                                          item.createdAt,
                                                      ).toLocaleDateString()
                                                    : ''}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            </SettingsRow>
                        ) : null}

                        {can.deleteTeam ? (
                            <SettingsRow
                                id="delete-team"
                                title="Danger zone"
                                description="Actions here can't be undone."
                            >
                                <div className="flex flex-wrap items-center gap-4 rounded-xl border border-destructive/40 bg-destructive/5 p-5">
                                    <TriangleAlert className="size-5 shrink-0 text-destructive" />
                                    <div className="min-w-0 flex-1">
                                        <p className="text-sm font-medium">
                                            Delete {team.name}
                                        </p>
                                        <p className="text-xs text-muted-foreground">
                                            Permanently removes the team for
                                            every member.
                                        </p>
                                    </div>
                                    <Button
                                        variant="destructive"
                                        size="sm"
                                        onClick={() => {
                                            setDeleteConfirm('');
                                            setDeleteModalOpen(true);
                                        }}
                                    >
                                        <Trash2 className="size-3.5" />
                                        Delete team
                                    </Button>
                                </div>
                            </SettingsRow>
                        ) : null}
                    </>
                ) : (
                    <div className="grid gap-6 lg:grid-cols-[1fr_300px]">
                        <div className="flex min-w-0 flex-col gap-6">
                            {/* MEMBERS */}
                            <section
                                aria-labelledby="members"
                                className="overflow-hidden rounded-xl border bg-card"
                            >
                                <div className="flex flex-wrap items-center justify-between gap-3 border-b px-5 py-4">
                                    <div>
                                        <h2
                                            id="members"
                                            className="text-base font-semibold"
                                        >
                                            Members{' '}
                                            <span className="text-muted-foreground">
                                                {members.length}
                                                {stats?.memberQuota.limit
                                                    ? ` / ${stats.memberQuota.limit}`
                                                    : ''}
                                            </span>
                                        </h2>
                                        <p className="text-xs text-muted-foreground">
                                            Control who can access servers,
                                            apps, databases, and billing.
                                        </p>
                                    </div>
                                    {members.length > 3 ? (
                                        <div className="relative w-full sm:w-56">
                                            <Search className="pointer-events-none absolute top-2.5 left-2.5 size-3.5 text-muted-foreground" />
                                            <Input
                                                value={memberQuery}
                                                onChange={(e) =>
                                                    setMemberQuery(
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder="Filter members…"
                                                className="h-8 pl-8 text-xs"
                                            />
                                        </div>
                                    ) : null}
                                </div>

                                {errors.member ? (
                                    <div className="px-5 pt-3">
                                        <InputError message={errors.member} />
                                    </div>
                                ) : null}

                                <ul className="divide-y">
                                    {filteredMembers.map((member) => {
                                        const editable =
                                            can.manageMembers &&
                                            (member.role !== 'owner' ||
                                                can.makeOwners);

                                        return (
                                            <li
                                                key={member.ulid}
                                                className="flex flex-wrap items-center gap-3 px-5 py-3.5"
                                            >
                                                <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-primary/10 text-xs font-semibold text-primary">
                                                    {initials(member.name)}
                                                </span>
                                                <div className="min-w-0 flex-1">
                                                    <p className="flex items-center gap-2 text-sm font-medium">
                                                        <span className="truncate">
                                                            {member.name}
                                                        </span>
                                                        {member.isYou ? (
                                                            <span className="rounded-full bg-muted px-2 py-0.5 text-[10px] font-medium text-muted-foreground">
                                                                You
                                                            </span>
                                                        ) : null}
                                                    </p>
                                                    <p className="truncate text-xs text-muted-foreground">
                                                        {member.email}
                                                    </p>
                                                    {member.restrictToAssignedSites ||
                                                    member.customPermissions !==
                                                        null ? (
                                                        <div className="mt-1.5 flex flex-wrap items-center gap-1.5">
                                                            {member.restrictToAssignedSites ? (
                                                                <span className="inline-flex items-center gap-1 rounded-full border border-amber-500/30 bg-amber-500/10 px-2 py-0.5 text-[10px] font-medium text-amber-700 dark:text-amber-300">
                                                                    <AppWindow className="size-2.5" />
                                                                    {member
                                                                        .assignedAppUlids
                                                                        .length ===
                                                                    0
                                                                        ? 'Scoped: 0 sites'
                                                                        : `Scoped: ${member.assignedAppUlids
                                                                              .map(
                                                                                  (
                                                                                      id,
                                                                                  ) =>
                                                                                      teamApps.find(
                                                                                          (
                                                                                              a,
                                                                                          ) =>
                                                                                              a.ulid ===
                                                                                              id,
                                                                                      )
                                                                                          ?.name ??
                                                                                      'Site',
                                                                              )
                                                                              .join(', ')}`}
                                                                </span>
                                                            ) : null}
                                                            {member.customPermissions !==
                                                            null ? (
                                                                <span className="inline-flex items-center gap-1 rounded-full border border-violet-500/30 bg-violet-500/10 px-2 py-0.5 text-[10px] font-medium text-violet-700 dark:text-violet-300">
                                                                    <ShieldCheck className="size-2.5" />
                                                                    Custom
                                                                    privileges (
                                                                    {
                                                                        member
                                                                            .customPermissions
                                                                            .length
                                                                    }
                                                                    )
                                                                </span>
                                                            ) : null}
                                                        </div>
                                                    ) : null}
                                                </div>
                                                {editable &&
                                                member.role !== 'owner' ? (
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        className="h-8 gap-1.5 px-2.5 text-xs"
                                                        onClick={() =>
                                                            setAccessTarget(
                                                                member,
                                                            )
                                                        }
                                                    >
                                                        <ShieldCheck className="size-3.5 text-primary" />
                                                        Access &amp; Sites
                                                    </Button>
                                                ) : null}
                                                {editable ? (
                                                    <select
                                                        aria-label={`Role for ${member.name}`}
                                                        defaultValue={
                                                            member.role
                                                        }
                                                        onChange={(event) =>
                                                            changeRole(
                                                                member,
                                                                event.target
                                                                    .value,
                                                            )
                                                        }
                                                        className="h-8 rounded-md border border-input bg-background px-2.5 text-xs"
                                                    >
                                                        {roleOptions.map(
                                                            (role) => (
                                                                <option
                                                                    key={role}
                                                                    value={role}
                                                                >
                                                                    {capitalize(
                                                                        role,
                                                                    )}
                                                                </option>
                                                            ),
                                                        )}
                                                    </select>
                                                ) : (
                                                    <span
                                                        className={cn(
                                                            'inline-flex rounded-full border px-2.5 py-0.5 text-xs font-medium capitalize',
                                                            roleBadgeClass[
                                                                member.role
                                                            ],
                                                        )}
                                                        title={
                                                            roleHelp[
                                                                member.role
                                                            ]
                                                        }
                                                    >
                                                        {member.role}
                                                    </span>
                                                )}
                                                {member.isYou &&
                                                !(
                                                    team.personal &&
                                                    member.role === 'owner'
                                                ) ? (
                                                    <Button
                                                        variant="ghost"
                                                        size="sm"
                                                        onClick={() =>
                                                            setRemoveTarget(
                                                                member,
                                                            )
                                                        }
                                                    >
                                                        Leave team
                                                    </Button>
                                                ) : null}
                                                {!member.isYou && editable ? (
                                                    <Button
                                                        variant="ghost"
                                                        size="sm"
                                                        className="text-destructive hover:bg-destructive/10 hover:text-destructive"
                                                        onClick={() =>
                                                            setRemoveTarget(
                                                                member,
                                                            )
                                                        }
                                                    >
                                                        <UserMinus className="size-3.5" />
                                                        Remove
                                                    </Button>
                                                ) : null}
                                            </li>
                                        );
                                    })}
                                </ul>
                            </section>

                            {/* INVITE */}
                            {can.manageMembers ? (
                                <section
                                    aria-labelledby="invite"
                                    className="overflow-hidden rounded-xl border bg-card"
                                >
                                    <div className="border-b px-5 py-4">
                                        <h2
                                            id="invite"
                                            className="flex items-center gap-2 text-base font-semibold"
                                        >
                                            <MailPlus className="size-4 text-primary" />
                                            Invite teammates
                                        </h2>
                                        <p className="mt-0.5 text-xs text-muted-foreground">
                                            Invitations expire after 7 days. You
                                            can also copy a direct invite link
                                            once sent.
                                        </p>
                                    </div>

                                    <Form
                                        action={`${base}/invitations`}
                                        method="post"
                                        resetOnSuccess
                                        options={{ preserveScroll: true }}
                                        className="flex flex-col gap-3 p-5 sm:flex-row sm:items-end"
                                    >
                                        {({
                                            processing,
                                            errors: formErrors,
                                        }) => (
                                            <>
                                                <div className="grid flex-1 gap-1.5">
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
                                                        message={
                                                            formErrors.email
                                                        }
                                                    />
                                                </div>
                                                <div className="grid gap-1.5">
                                                    <Label htmlFor="invite-role">
                                                        Role
                                                    </Label>
                                                    <select
                                                        id="invite-role"
                                                        name="role"
                                                        defaultValue="developer"
                                                        className="h-9 rounded-md border border-input bg-background px-3 text-sm"
                                                    >
                                                        {roles.map((role) => (
                                                            <option
                                                                key={role}
                                                                value={role}
                                                            >
                                                                {capitalize(
                                                                    role,
                                                                )}
                                                            </option>
                                                        ))}
                                                    </select>
                                                    <InputError
                                                        message={
                                                            formErrors.role
                                                        }
                                                    />
                                                </div>
                                                <Button disabled={processing}>
                                                    {processing
                                                        ? 'Sending…'
                                                        : 'Send invitation'}
                                                </Button>
                                            </>
                                        )}
                                    </Form>

                                    {invitations.length > 0 ? (
                                        <div className="border-t">
                                            <p className="bg-muted/40 px-5 py-2 text-xs font-medium text-muted-foreground">
                                                Pending invitations
                                            </p>
                                            <ul className="divide-y">
                                                {invitations.map(
                                                    (invitation) => (
                                                        <li
                                                            key={
                                                                invitation.ulid
                                                            }
                                                            className="flex flex-wrap items-center gap-3 px-5 py-3 text-sm"
                                                        >
                                                            <div className="min-w-0 flex-1">
                                                                <p className="truncate font-medium">
                                                                    {
                                                                        invitation.email
                                                                    }
                                                                </p>
                                                                <p className="text-xs text-muted-foreground">
                                                                    <span className="capitalize">
                                                                        {
                                                                            invitation.role
                                                                        }
                                                                    </span>{' '}
                                                                    ·{' '}
                                                                    {invitation.expired ? (
                                                                        <span className="text-destructive">
                                                                            Expired
                                                                        </span>
                                                                    ) : (
                                                                        `Expires ${new Date(
                                                                            invitation.expiresAt,
                                                                        ).toLocaleDateString()}`
                                                                    )}
                                                                </p>
                                                            </div>
                                                            <div className="inline-flex items-center gap-1">
                                                                {invitation.acceptUrl ? (
                                                                    <Button
                                                                        type="button"
                                                                        variant="ghost"
                                                                        size="sm"
                                                                        onClick={() =>
                                                                            copy(
                                                                                invitation.acceptUrl ??
                                                                                    '',
                                                                            )
                                                                        }
                                                                    >
                                                                        {copied ===
                                                                        invitation.acceptUrl ? (
                                                                            <Check className="size-3.5 text-emerald-600" />
                                                                        ) : (
                                                                            <Copy className="size-3.5" />
                                                                        )}
                                                                        {copied ===
                                                                        invitation.acceptUrl
                                                                            ? 'Copied'
                                                                            : 'Copy link'}
                                                                    </Button>
                                                                ) : null}
                                                                <Button
                                                                    type="button"
                                                                    variant="ghost"
                                                                    size="sm"
                                                                    onClick={() =>
                                                                        router.post(
                                                                            `${base}/invitations/${invitation.ulid}/resend`,
                                                                            {},
                                                                            {
                                                                                preserveScroll: true,
                                                                            },
                                                                        )
                                                                    }
                                                                >
                                                                    <RefreshCw className="size-3.5" />
                                                                    Renew
                                                                </Button>
                                                                <Button
                                                                    type="button"
                                                                    variant="ghost"
                                                                    size="sm"
                                                                    className="text-destructive"
                                                                    onClick={() =>
                                                                        router.delete(
                                                                            `${base}/invitations/${invitation.ulid}`,
                                                                            {
                                                                                preserveScroll: true,
                                                                            },
                                                                        )
                                                                    }
                                                                >
                                                                    Cancel
                                                                </Button>
                                                            </div>
                                                        </li>
                                                    ),
                                                )}
                                            </ul>
                                        </div>
                                    ) : null}
                                </section>
                            ) : null}
                        </div>

                        {/* ROLE PERMISSIONS */}
                        <aside className="h-fit rounded-xl border bg-card p-5">
                            <h2 className="flex items-center gap-1.5 text-sm font-semibold">
                                <KeyRound className="size-4 text-primary" />
                                Role permissions
                            </h2>
                            <dl className="mt-4 space-y-3 text-xs">
                                {(
                                    Object.entries(roleHelp) as [
                                        TeamRole,
                                        string,
                                    ][]
                                ).map(([role, desc]) => (
                                    <div key={role} className="flex gap-2.5">
                                        <dt>
                                            <span
                                                className={cn(
                                                    'inline-flex w-[74px] justify-center rounded-full border px-2 py-0.5 font-medium capitalize',
                                                    roleBadgeClass[role],
                                                )}
                                            >
                                                {role}
                                            </span>
                                        </dt>
                                        <dd className="flex-1 text-muted-foreground">
                                            {desc}
                                        </dd>
                                    </div>
                                ))}
                            </dl>
                        </aside>
                    </div>
                )}
            </div>

            {/* REMOVE / LEAVE MEMBER MODAL */}
            <Dialog
                open={removeTarget !== null}
                onOpenChange={(open) => !open && setRemoveTarget(null)}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            {removeTarget?.isYou
                                ? `Leave ${team.name}?`
                                : `Remove ${removeTarget?.name}?`}
                        </DialogTitle>
                        <DialogDescription>
                            {removeTarget?.isYou
                                ? `You will lose access to ${team.name}'s servers, apps, and databases.`
                                : `${removeTarget?.name} (${removeTarget?.email}) will immediately lose access to ${team.name}.`}
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setRemoveTarget(null)}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            onClick={confirmRemoveMember}
                        >
                            {removeTarget?.isYou ? 'Leave team' : 'Remove'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* DELETE TEAM MODAL */}
            <MemberAccessDialog
                open={accessTarget !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setAccessTarget(null);
                    }
                }}
                teamBaseUrl={base}
                member={accessTarget}
                roles={roles}
                availablePermissions={availablePermissions}
                rolePermissions={rolePermissions}
                teamApps={teamApps}
            />

            <Dialog open={deleteModalOpen} onOpenChange={setDeleteModalOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Delete {team.name}</DialogTitle>
                        <DialogDescription>
                            This action cannot be undone. Type{' '}
                            <span className="font-mono font-semibold text-foreground">
                                {team.name}
                            </span>{' '}
                            to confirm.
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        onSubmit={submitDeleteTeam}
                        className="flex flex-col gap-4"
                    >
                        <Input
                            value={deleteConfirm}
                            onChange={(e) => setDeleteConfirm(e.target.value)}
                            placeholder={team.name}
                            autoComplete="off"
                        />
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setDeleteModalOpen(false)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                variant="destructive"
                                disabled={deleteConfirm !== team.name}
                            >
                                Delete team
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}
