import { Head, Link, useForm, usePage } from '@inertiajs/react';
import {
    AppWindow,
    ArrowRight,
    BookOpen,
    Database,
    FileCode2,
    Globe,
    HardDrive,
    Layers,
    Plus,
    Server as ServerIcon,
    ShieldCheck,
    Store,
} from 'lucide-react';
import { type FormEvent, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import {
    type ActivityItem,
    ActivityFeed,
    type DashboardHealth,
    type DashboardSummary,
    FleetUtilization,
    HealthCard,
    type ResourceRow,
    ResourceList,
    SummaryCards,
} from '@/components/upentra/dashboard-overview';
import { cn } from '@/lib/utils';
import { dashboard } from '@/routes';

type MoveServer = {
    ulid: string;
    name: string;
    ipv4: string | null;
    region: string | null;
};

type ProjectTab = 'resources' | 'activity' | 'settings';

const CREATE_CARDS = [
    {
        title: 'Spin up a Cloud Server',
        description:
            'Provision Ubuntu 24.04 on DigitalOcean, Hetzner, or BYO IP',
        href: '/servers/create',
        icon: ServerIcon,
    },
    {
        title: 'Deploy a 1-Click Marketplace App',
        description: 'Launch WordPress, n8n, Ghost, Directus & 12+ stacks',
        href: '/marketplace',
        icon: Store,
    },
    {
        title: 'Create a Managed Database',
        description: 'Managed MySQL 8 & PostgreSQL databases for your apps',
        href: '/databases',
        icon: Database,
    },
    {
        title: 'Configure Automated Backups',
        description: 'Deliver archives to S3, Cloudflare R2, or Backblaze B2',
        href: '/backups',
        icon: HardDrive,
    },
    {
        title: 'Create an App',
        description: 'Deploy applications directly from your Git repository',
        href: '/apps/create',
        icon: AppWindow,
    },
    {
        title: 'Manage Networking & DNS',
        description:
            'Manage custom domains, wildcard DNS, and SSL in one place',
        href: '/domains',
        icon: Globe,
    },
];

export default function Dashboard({
    summary,
    health,
    resources,
    activity,
    utilizationRanges,
    servers,
    targetTeams = [],
    isDefaultProject = true,
}: {
    summary: DashboardSummary;
    health: DashboardHealth;
    resources: ResourceRow[];
    activity: ActivityItem[];
    utilizationRanges: Array<'1h' | '24h' | '7d' | '30d'>;
    servers: MoveServer[];
    targetTeams?: Array<{ ulid: string; name: string }>;
    isDefaultProject?: boolean;
}) {
    const { currentTeam } = usePage().props;
    const [tab, setTab] = useState<ProjectTab>('resources');

    const [moveOpen, setMoveOpen] = useState(false);
    const moveForm = useForm({
        server_ulids: [] as string[],
        target_team_ulid: targetTeams[0]?.ulid ?? '',
    });

    const submitMove = (e: FormEvent) => {
        e.preventDefault();
        moveForm.post('/dashboard/move-resources', {
            preserveScroll: true,
            onSuccess: () => {
                setMoveOpen(false);
                moveForm.reset('server_ulids');
            },
        });
    };

    const toggleMoveServer = (ulid: string, checked: boolean) => {
        moveForm.setData(
            'server_ulids',
            checked
                ? [...moveForm.data.server_ulids, ulid]
                : moveForm.data.server_ulids.filter((id) => id !== ulid),
        );
    };

    return (
        <>
            <Head title={currentTeam?.name ?? 'Project'} />
            <div className="mx-auto flex w-full max-w-[1440px] flex-1 flex-col gap-8 p-6 lg:p-10">
                {/* PROJECT HERO HEADER */}
                <header className="flex flex-wrap items-start justify-between gap-4">
                    <div className="flex items-center gap-4">
                        <div
                            aria-hidden="true"
                            className="relative flex size-13 shrink-0 items-center justify-center overflow-hidden rounded-lg bg-gradient-to-br from-teal-400 via-cyan-500 to-sky-600 shadow-xs"
                        >
                            <div className="absolute -right-2 -bottom-2 size-8 rotate-12 bg-white/25" />
                            <Layers className="relative size-6 text-white" />
                        </div>
                        <div>
                            <div className="flex flex-wrap items-center gap-2.5">
                                <h1 className="text-2xl font-bold tracking-tight lg:text-3xl">
                                    {currentTeam?.name ?? 'Default Project'}
                                </h1>
                                {isDefaultProject ? (
                                    <span className="rounded-full bg-slate-600 px-2.5 py-0.5 text-[11px] font-semibold text-white dark:bg-slate-700">
                                        Default
                                    </span>
                                ) : null}
                            </div>
                            <p className="mt-1 text-xs text-muted-foreground">
                                Update your project information under{' '}
                                <button
                                    type="button"
                                    onClick={() => setTab('settings')}
                                    className="font-medium text-primary hover:underline"
                                >
                                    Settings
                                </button>
                            </p>
                        </div>
                    </div>

                    <div className="flex items-center gap-2">
                        <Button
                            type="button"
                            size="sm"
                            className="rounded-full px-4 font-medium"
                            onClick={() => setMoveOpen(true)}
                        >
                            <ArrowRight className="mr-1.5 size-3.5" />
                            Move Resources
                        </Button>
                    </div>
                </header>

                {/* HORIZONTAL PROJECT TABS */}
                <div
                    role="tablist"
                    aria-label="Project sections"
                    className="flex gap-2 border-b"
                >
                    {(
                        [
                            { key: 'resources', label: 'Resources' },
                            { key: 'activity', label: 'Activity' },
                            { key: 'settings', label: 'Settings' },
                        ] as const
                    ).map((item) => (
                        <button
                            key={item.key}
                            type="button"
                            role="tab"
                            aria-selected={tab === item.key}
                            onClick={() => setTab(item.key)}
                            className={cn(
                                '-mb-px border-b-2 border-transparent px-3 py-2.5 text-sm font-medium text-muted-foreground transition-colors hover:text-foreground',
                                tab === item.key &&
                                    'border-primary text-primary',
                            )}
                        >
                            {item.label}
                        </button>
                    ))}
                </div>

                {/* TAB: RESOURCES */}
                {tab === 'resources' ? (
                    <div className="flex flex-col gap-10">
                        <SummaryCards summary={summary} />

                        <div className="grid items-start gap-6 xl:grid-cols-[1fr_2fr]">
                            <HealthCard health={health} />
                            <FleetUtilization ranges={utilizationRanges} />
                        </div>

                        <ResourceList resources={resources} />

                        {/* CREATE SOMETHING NEW + LEARN MORE */}
                        <div className="grid items-start gap-8 lg:grid-cols-[1.85fr_1fr]">
                            <section className="space-y-4">
                                <h2 className="text-sm font-semibold">
                                    Create something new
                                </h2>
                                <div className="grid gap-3.5 sm:grid-cols-2">
                                    {CREATE_CARDS.map((card) => (
                                        <Link
                                            key={card.title}
                                            href={card.href}
                                            className="group flex items-start gap-3.5 rounded-xl border bg-card p-4 shadow-2xs transition-all hover:border-primary/50 hover:shadow-xs"
                                        >
                                            <div className="mt-0.5 flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary transition-colors group-hover:bg-primary group-hover:text-primary-foreground">
                                                <card.icon className="size-4" />
                                            </div>
                                            <div className="min-w-0">
                                                <div className="text-sm font-semibold text-primary group-hover:underline">
                                                    {card.title}
                                                </div>
                                                <p className="mt-0.5 text-xs leading-relaxed text-muted-foreground">
                                                    {card.description}
                                                </p>
                                            </div>
                                        </Link>
                                    ))}
                                </div>
                            </section>

                            <aside className="space-y-4">
                                <h2 className="text-sm font-semibold">
                                    Learn more
                                </h2>
                                <div className="space-y-5 rounded-xl border bg-primary/[0.03] p-5">
                                    <Link
                                        href="/docs/api"
                                        className="group flex items-start gap-3"
                                    >
                                        <BookOpen className="mt-0.5 size-4 shrink-0 text-primary" />
                                        <div>
                                            <div className="text-sm font-semibold text-primary group-hover:underline">
                                                Platform Docs ↗
                                            </div>
                                            <p className="mt-0.5 text-xs text-muted-foreground">
                                                Technical overview,
                                                zero-downtime releases, and
                                                server stack reference.
                                            </p>
                                        </div>
                                    </Link>

                                    <Link
                                        href="/marketplace"
                                        className="group flex items-start gap-3"
                                    >
                                        <Store className="mt-0.5 size-4 shrink-0 text-primary" />
                                        <div>
                                            <div className="text-sm font-semibold text-primary group-hover:underline">
                                                1-Click Templates ↗
                                            </div>
                                            <p className="mt-0.5 text-xs text-muted-foreground">
                                                Pre-built Docker Compose stacks
                                                with automatic Let&apos;s
                                                Encrypt HTTPS.
                                            </p>
                                        </div>
                                    </Link>

                                    <Link
                                        href="/settings/api-tokens"
                                        className="group flex items-start gap-3"
                                    >
                                        <FileCode2 className="mt-0.5 size-4 shrink-0 text-primary" />
                                        <div>
                                            <div className="text-sm font-semibold text-primary group-hover:underline">
                                                API &amp; Sanctum Tokens ↗
                                            </div>
                                            <p className="mt-0.5 text-xs text-muted-foreground">
                                                Automate servers and deployments
                                                programmatically using API v1.
                                            </p>
                                        </div>
                                    </Link>

                                    {currentTeam ? (
                                        <Link
                                            href={`/teams/${currentTeam.ulid}/ip-restrictions`}
                                            className="group flex items-start gap-3"
                                        >
                                            <ShieldCheck className="mt-0.5 size-4 shrink-0 text-primary" />
                                            <div>
                                                <div className="text-sm font-semibold text-primary group-hover:underline">
                                                    Security &amp; IP Allowlist
                                                    ↗
                                                </div>
                                                <p className="mt-0.5 text-xs text-muted-foreground">
                                                    Lock down project dashboard
                                                    and API access by CIDR
                                                    range.
                                                </p>
                                            </div>
                                        </Link>
                                    ) : null}
                                </div>
                            </aside>
                        </div>
                    </div>
                ) : null}

                {/* TAB: ACTIVITY */}
                {tab === 'activity' ? (
                    <ActivityFeed
                        items={activity}
                        auditHref={
                            currentTeam
                                ? `/teams/${currentTeam.ulid}/audit-logs`
                                : null
                        }
                    />
                ) : null}

                {/* TAB: SETTINGS */}
                {tab === 'settings' ? (
                    <div className="max-w-2xl rounded-xl border bg-card p-6">
                        <h2 className="text-base font-semibold">
                            Project &amp; Team Settings
                        </h2>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Manage members, roles, cloud provider credentials,
                            notification webhooks, IP allowlists, and billing
                            for {currentTeam?.name ?? 'this project'}.
                        </p>
                        {currentTeam ? (
                            <div className="mt-5 flex flex-wrap gap-2.5">
                                <Button asChild size="sm">
                                    <Link
                                        href={`/teams/${currentTeam.ulid}/settings`}
                                    >
                                        Members &amp; Roles
                                    </Link>
                                </Button>
                                <Button variant="outline" size="sm" asChild>
                                    <Link
                                        href={`/teams/${currentTeam.ulid}/providers`}
                                    >
                                        Cloud Providers
                                    </Link>
                                </Button>
                                <Button variant="outline" size="sm" asChild>
                                    <Link
                                        href={`/teams/${currentTeam.ulid}/notifications`}
                                    >
                                        Notifications
                                    </Link>
                                </Button>
                                <Button variant="outline" size="sm" asChild>
                                    <Link
                                        href={`/teams/${currentTeam.ulid}/billing`}
                                    >
                                        Billing
                                    </Link>
                                </Button>
                            </div>
                        ) : null}
                    </div>
                ) : null}
            </div>

            {/* MOVE RESOURCES DIALOG */}
            <Dialog open={moveOpen} onOpenChange={setMoveOpen}>
                <DialogContent className="sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>
                            Move Resources to Another Project
                        </DialogTitle>
                        <DialogDescription>
                            Move selected servers (along with their deployed
                            applications, domains, databases, and backups) to
                            another project you own.
                        </DialogDescription>
                    </DialogHeader>

                    {targetTeams.length === 0 ? (
                        <div className="space-y-4 py-2 text-sm text-muted-foreground">
                            <p>
                                You only have one project right now. Create a
                                second project first to move resources between
                                projects.
                            </p>
                            <Button asChild size="sm">
                                <Link href="/teams/create">
                                    <Plus className="mr-1.5 size-4" />
                                    Create New Project
                                </Link>
                            </Button>
                        </div>
                    ) : servers.length === 0 ? (
                        <p className="py-2 text-sm text-muted-foreground">
                            This project has no servers to move yet.
                        </p>
                    ) : (
                        <form onSubmit={submitMove} className="space-y-4">
                            <div className="space-y-2">
                                <Label>Select servers to move</Label>
                                <div className="max-h-48 divide-y overflow-auto rounded-lg border">
                                    {servers.map((s) => (
                                        <label
                                            key={s.ulid}
                                            className="flex cursor-pointer items-center gap-3 px-3 py-2.5 text-sm hover:bg-muted/50"
                                        >
                                            <Checkbox
                                                checked={moveForm.data.server_ulids.includes(
                                                    s.ulid,
                                                )}
                                                onCheckedChange={(on) =>
                                                    toggleMoveServer(
                                                        s.ulid,
                                                        on === true,
                                                    )
                                                }
                                            />
                                            <span className="font-medium">
                                                {s.name}
                                            </span>
                                            <span className="ml-auto font-mono text-xs text-muted-foreground">
                                                {s.ipv4 ?? s.region}
                                            </span>
                                        </label>
                                    ))}
                                </div>
                                <InputError
                                    message={moveForm.errors.server_ulids}
                                />
                            </div>

                            <div className="space-y-1.5">
                                <Label htmlFor="target_team">
                                    Destination project
                                </Label>
                                <select
                                    id="target_team"
                                    value={moveForm.data.target_team_ulid}
                                    onChange={(e) =>
                                        moveForm.setData(
                                            'target_team_ulid',
                                            e.target.value,
                                        )
                                    }
                                    className="flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                >
                                    {targetTeams.map((t) => (
                                        <option key={t.ulid} value={t.ulid}>
                                            {t.name}
                                        </option>
                                    ))}
                                </select>
                                <InputError
                                    message={moveForm.errors.target_team_ulid}
                                />
                            </div>

                            <div className="flex justify-end gap-2 pt-2">
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => setMoveOpen(false)}
                                >
                                    Cancel
                                </Button>
                                <Button
                                    type="submit"
                                    disabled={
                                        moveForm.processing ||
                                        moveForm.data.server_ulids.length === 0
                                    }
                                >
                                    Move Resources
                                </Button>
                            </div>
                        </form>
                    )}
                </DialogContent>
            </Dialog>
        </>
    );
}

Dashboard.layout = {
    breadcrumbs: [
        {
            title: 'Project',
            href: dashboard(),
        },
    ],
};
