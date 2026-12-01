import { Link, usePage } from '@inertiajs/react';
import {
    Activity,
    Bell,
    Cloud,
    CreditCard,
    type LucideIcon,
    Settings,
    Shield,
    Users,
} from 'lucide-react';
import { type ReactNode, useEffect, useRef } from 'react';
import { cn } from '@/lib/utils';
import type { TeamRole } from '@/types';

export type TeamSettingsTab =
    | 'general'
    | 'members'
    | 'notifications'
    | 'providers'
    | 'activity'
    | 'ip'
    | 'billing';

type TabDef = {
    key: TeamSettingsTab;
    label: string;
    icon: LucideIcon;
    path: string;
    /** Roles that may open the tab; the server checks again either way. */
    roles?: TeamRole[];
};

const TABS: TabDef[] = [
    { key: 'general', label: 'General', icon: Settings, path: '/settings' },
    {
        key: 'members',
        label: 'Members',
        icon: Users,
        path: '/settings?tab=members',
    },
    {
        key: 'notifications',
        label: 'Notifications',
        icon: Bell,
        path: '/notifications',
    },
    {
        key: 'providers',
        label: 'Cloud providers',
        icon: Cloud,
        path: '/providers',
        roles: ['owner', 'admin'],
    },
    {
        key: 'activity',
        label: 'Activity log',
        icon: Activity,
        path: '/audit-logs',
        roles: ['owner', 'admin'],
    },
    {
        key: 'ip',
        label: 'IP allowlist',
        icon: Shield,
        path: '/ip-restrictions',
        roles: ['owner', 'admin'],
    },
    {
        key: 'billing',
        label: 'Billing',
        icon: CreditCard,
        path: '/billing',
        roles: ['owner'],
    },
];

/**
 * Header shared by every team settings page: team name, optional badges and
 * actions, and a tab bar linking the team's settings pages.
 */
export function TeamSettingsTabs({
    team,
    active,
    badges,
    actions,
}: {
    team: { ulid: string; name: string };
    active: TeamSettingsTab;
    badges?: ReactNode;
    actions?: ReactNode;
}) {
    const { currentTeam } = usePage().props;
    // Only the current team's role is shared with every page; for any other
    // team show every tab and let the server decide.
    const role =
        currentTeam?.ulid === team.ulid ? (currentTeam.role ?? null) : null;
    const activeRef = useRef<HTMLAnchorElement>(null);
    useEffect(() => {
        activeRef.current?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }, [active]);
    const tabs = TABS.filter(
        (t) => !t.roles || role === null || t.roles.includes(role),
    );

    return (
        <div className="flex flex-col gap-5">
            <div className="flex flex-wrap items-end justify-between gap-4">
                <div className="min-w-0">
                    <p className="text-sm text-muted-foreground">
                        Team settings
                    </p>
                    <div className="mt-1 flex flex-wrap items-center gap-2.5">
                        <h1 className="truncate text-3xl font-semibold tracking-tight">
                            {team.name}
                        </h1>
                        {badges}
                    </div>
                </div>
                {actions ? (
                    <div className="flex flex-wrap items-center gap-2">
                        {actions}
                    </div>
                ) : null}
            </div>

            <nav
                aria-label="Team settings"
                className="-mx-1 overflow-x-auto border-b [scrollbar-width:none] [&::-webkit-scrollbar]:hidden"
            >
                <ul className="flex min-w-max gap-1 px-1">
                    {tabs.map((tab) => {
                        const isActive = tab.key === active;

                        return (
                            <li key={tab.key}>
                                <Link
                                    href={`/teams/${team.ulid}${tab.path}`}
                                    preserveScroll={
                                        tab.key === 'general' ||
                                        tab.key === 'members'
                                    }
                                    ref={isActive ? activeRef : undefined}
                                    aria-current={isActive ? 'page' : undefined}
                                    className={cn(
                                        'relative -mb-px flex items-center gap-2 border-b-2 px-3 pt-1 pb-3 text-sm font-medium transition-colors',
                                        isActive
                                            ? 'border-primary text-foreground'
                                            : 'border-transparent text-muted-foreground hover:border-border hover:text-foreground',
                                    )}
                                >
                                    <tab.icon
                                        className={cn(
                                            'size-4',
                                            isActive && 'text-primary',
                                        )}
                                    />
                                    {tab.label}
                                </Link>
                            </li>
                        );
                    })}
                </ul>
            </nav>
        </div>
    );
}
