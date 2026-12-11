import { Link, router, usePage } from '@inertiajs/react';
import {
    AppWindow,
    ChevronDown,
    Database,
    HelpCircle,
    LogOut,
    Monitor,
    Moon,
    Plus,
    Search,
    Server,
    Settings,
    Store,
    Sun,
    UserRound,
    Users,
} from 'lucide-react';
import { useState } from 'react';
import { Breadcrumbs } from '@/components/breadcrumbs';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { SidebarTrigger } from '@/components/ui/sidebar';
import { AlertBell } from '@/components/upentra/alert-bell';
import { CommandPalette } from '@/components/upentra/command-palette';
import { type Appearance, useAppearance } from '@/hooks/use-appearance';
import { useInitials } from '@/hooks/use-initials';
import { useMobileNavigation } from '@/hooks/use-mobile-navigation';
import { logout } from '@/routes';
import { edit as editProfile } from '@/routes/profile';
import type { BreadcrumbItem as BreadcrumbItemType } from '@/types';

const nextAppearance: Record<Appearance, Appearance> = {
    light: 'dark',
    dark: 'system',
    system: 'light',
};

const appearanceLabel: Record<Appearance, string> = {
    light: 'Light theme',
    dark: 'Dark theme',
    system: 'System theme',
};

function ThemeToggle() {
    const { appearance, updateAppearance } = useAppearance();
    const Icon =
        appearance === 'light' ? Sun : appearance === 'dark' ? Moon : Monitor;

    return (
        <Button
            variant="ghost"
            size="icon"
            onClick={() => updateAppearance(nextAppearance[appearance])}
            aria-label={`${appearanceLabel[appearance]}. Switch to ${appearanceLabel[nextAppearance[appearance]].toLowerCase()}`}
            title={appearanceLabel[appearance]}
        >
            <Icon className="size-4" />
        </Button>
    );
}

function ProfileMenu() {
    const { auth, currentTeam } = usePage().props;
    const getInitials = useInitials();
    const cleanup = useMobileNavigation();

    if (!auth.user) {
        return null;
    }

    const user = auth.user;

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <button
                    type="button"
                    className="flex items-center gap-2 rounded-full border bg-background py-1 pr-2.5 pl-1 text-sm font-medium transition-colors hover:bg-muted data-[state=open]:bg-muted"
                    aria-label={`Account menu for ${user.name}`}
                    data-test="profile-menu-button"
                >
                    <Avatar className="size-7 overflow-hidden rounded-full">
                        <AvatarImage src={user.avatar} alt="" />
                        <AvatarFallback className="bg-primary text-[11px] font-semibold text-primary-foreground">
                            {getInitials(user.name)}
                        </AvatarFallback>
                    </Avatar>
                    <span className="hidden max-w-[120px] truncate md:inline">
                        {user.name}
                    </span>
                    <ChevronDown className="size-3.5 text-muted-foreground" />
                </button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="w-64">
                <DropdownMenuLabel className="p-0 font-normal">
                    <div className="flex items-center gap-2.5 px-2 py-2">
                        <Avatar className="size-9 overflow-hidden rounded-full">
                            <AvatarImage src={user.avatar} alt="" />
                            <AvatarFallback className="bg-primary text-xs font-semibold text-primary-foreground">
                                {getInitials(user.name)}
                            </AvatarFallback>
                        </Avatar>
                        <div className="grid min-w-0 flex-1 leading-tight">
                            <span className="truncate text-sm font-medium">
                                {user.name}
                            </span>
                            <span className="truncate text-xs text-muted-foreground">
                                {user.email}
                            </span>
                        </div>
                    </div>
                </DropdownMenuLabel>
                <DropdownMenuSeparator />
                <DropdownMenuGroup>
                    <DropdownMenuItem asChild>
                        <Link
                            href={editProfile()}
                            prefetch
                            onClick={cleanup}
                            className="cursor-pointer"
                        >
                            <UserRound className="size-4" />
                            Profile settings
                        </Link>
                    </DropdownMenuItem>
                    {currentTeam ? (
                        <DropdownMenuItem asChild>
                            <Link
                                href={`/teams/${currentTeam.ulid}/settings`}
                                onClick={cleanup}
                                className="cursor-pointer"
                            >
                                <Settings className="size-4" />
                                <span className="flex-1">General settings</span>
                                <span className="max-w-[90px] truncate text-xs text-muted-foreground">
                                    {currentTeam.name}
                                </span>
                            </Link>
                        </DropdownMenuItem>
                    ) : null}
                </DropdownMenuGroup>
                <DropdownMenuSeparator />
                <DropdownMenuItem asChild>
                    <Link
                        href={logout()}
                        as="button"
                        onClick={() => {
                            cleanup();
                            router.flushAll();
                        }}
                        className="w-full cursor-pointer"
                        data-test="logout-button"
                    >
                        <LogOut className="size-4" />
                        Log out
                    </Link>
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

export function AppSidebarHeader({
    breadcrumbs = [],
}: {
    breadcrumbs?: BreadcrumbItemType[];
}) {
    const { currentTeam } = usePage().props;
    const [paletteOpen, setPaletteOpen] = useState(false);
    const isMac =
        typeof navigator !== 'undefined' && /Mac/i.test(navigator.platform);

    return (
        <header className="flex h-15 shrink-0 items-center justify-between gap-4 border-b border-border bg-card px-4 lg:px-6">
            <div className="flex min-w-0 flex-1 items-center gap-3">
                <SidebarTrigger className="-ml-1" />
                <button
                    type="button"
                    onClick={() => setPaletteOpen(true)}
                    className="hidden h-9 w-full max-w-md items-center gap-2.5 rounded-md border border-input bg-background px-3 text-sm text-muted-foreground transition-colors hover:border-ring/50 sm:flex"
                >
                    <Search className="size-4 shrink-0" aria-hidden="true" />
                    <span className="flex-1 truncate text-left">
                        Search resources, pages, or public IP (
                        {isMac ? '⌘K' : 'Ctrl+K'})
                    </span>
                </button>
                {breadcrumbs.length > 0 ? (
                    <div className="hidden xl:block">
                        <Breadcrumbs breadcrumbs={breadcrumbs} />
                    </div>
                ) : null}
            </div>

            <div className="flex items-center gap-2">
                <Button
                    variant="ghost"
                    size="icon"
                    onClick={() => setPaletteOpen(true)}
                    className="sm:hidden"
                    aria-label="Search"
                >
                    <Search className="size-4" />
                </Button>

                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <Button
                            size="sm"
                            className="rounded-full px-4 font-medium"
                        >
                            Create
                            <ChevronDown className="ml-1.5 size-3.5" />
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end" className="w-56">
                        <DropdownMenuItem asChild>
                            <Link
                                href="/servers/create"
                                className="cursor-pointer"
                            >
                                <Server className="mr-2 size-4 text-primary" />
                                <div>
                                    <div className="font-medium">Servers</div>
                                    <div className="text-xs text-muted-foreground">
                                        Cloud VMs &amp; BYO Ubuntu
                                    </div>
                                </div>
                            </Link>
                        </DropdownMenuItem>
                        <DropdownMenuItem asChild>
                            <Link
                                href="/apps/create"
                                className="cursor-pointer"
                            >
                                <AppWindow className="mr-2 size-4 text-primary" />
                                <div>
                                    <div className="font-medium">
                                        Applications
                                    </div>
                                    <div className="text-xs text-muted-foreground">
                                        Deploy from Git repository
                                    </div>
                                </div>
                            </Link>
                        </DropdownMenuItem>
                        <DropdownMenuItem asChild>
                            <Link href="/databases" className="cursor-pointer">
                                <Database className="mr-2 size-4 text-primary" />
                                <div>
                                    <div className="font-medium">Databases</div>
                                    <div className="text-xs text-muted-foreground">
                                        Managed MySQL &amp; PostgreSQL
                                    </div>
                                </div>
                            </Link>
                        </DropdownMenuItem>
                        <DropdownMenuItem asChild>
                            <Link
                                href="/marketplace"
                                className="cursor-pointer"
                            >
                                <Store className="mr-2 size-4 text-primary" />
                                <div>
                                    <div className="font-medium">
                                        Marketplace Apps
                                    </div>
                                    <div className="text-xs text-muted-foreground">
                                        WordPress, n8n, Ghost &amp; more
                                    </div>
                                </div>
                            </Link>
                        </DropdownMenuItem>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem asChild>
                            <Link
                                href="/teams/create"
                                className="cursor-pointer"
                            >
                                <Users className="mr-2 size-4" />
                                <span>New Team / Project</span>
                            </Link>
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>

                <Button
                    variant="ghost"
                    size="icon"
                    asChild
                    title="Platform Documentation"
                >
                    <Link href="/docs" aria-label="Platform Documentation">
                        <HelpCircle className="size-4" />
                    </Link>
                </Button>

                {currentTeam ? <AlertBell /> : null}

                <ThemeToggle />

                {!currentTeam ? (
                    <Button variant="outline" size="sm" asChild>
                        <Link href="/teams/create">
                            <Plus className="mr-1 size-3.5" />
                            Team
                        </Link>
                    </Button>
                ) : null}

                <ProfileMenu />
            </div>

            <CommandPalette open={paletteOpen} onOpenChange={setPaletteOpen} />
        </header>
    );
}
