import { Link, router, usePage } from '@inertiajs/react';
import {
    AppWindow,
    Bell,
    Cpu,
    BookOpen,
    Check,
    ChevronsUpDown,
    Container,
    CreditCard,
    DollarSign,
    Database,
    FileText,
    Folder,
    Globe,
    HardDrive,
    LayoutGrid,
    type LucideIcon,
    Plus,
    Rocket,
    Server,
    Settings,
    ShieldCheck,
    ShieldHalf,
    Star,
    Store,
} from 'lucide-react';
import AppLogo from '@/components/app-logo';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Sidebar,
    SidebarContent,
    SidebarGroup,
    SidebarGroupLabel,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    useSidebar,
} from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { useFavorites } from '@/hooks/use-favorites';
import { useIsMobile } from '@/hooks/use-mobile';
import { dashboard } from '@/routes';

type Item = {
    title: string;
    href: string;
    icon: LucideIcon;
    badge?: string;
};

const homeItems: Item[] = [
    { title: 'Home', href: dashboard().url, icon: LayoutGrid },
];

const infrastructureItems: Item[] = [
    { title: 'Servers', href: '/servers', icon: Server },
    { title: 'App Platform', href: '/apps', icon: AppWindow },
    { title: 'Databases', href: '/databases', icon: Database },
    { title: 'Networking & Domains', href: '/domains', icon: Globe },
    { title: 'Backups & Snapshots', href: '/backups', icon: HardDrive },
];

const operationsItems: Item[] = [
    { title: 'Deployments', href: '/deployments', icon: Rocket },
    { title: 'Alerts', href: '/alerts', icon: Bell },
    { title: 'Logs', href: '/logs', icon: FileText },
    { title: 'Processes', href: '/processes', icon: Cpu },
    { title: 'Security', href: '/security', icon: ShieldHalf },
];

const marketplaceItems: Item[] = [
    { title: 'Marketplace', href: '/marketplace', icon: Store },
];

function NavItems({ items }: { items: Item[] }) {
    const { isCurrentUrl, isCurrentOrParentUrl } = useCurrentUrl();

    return (
        <SidebarMenu>
            {items.map((item) => (
                <SidebarMenuItem key={item.title}>
                    <SidebarMenuButton
                        asChild
                        isActive={
                            item.href === dashboard().url
                                ? isCurrentUrl(item.href)
                                : isCurrentOrParentUrl(item.href)
                        }
                        tooltip={{ children: item.title }}
                        className="h-9 text-[15px]"
                    >
                        <Link href={item.href} prefetch>
                            <item.icon />
                            <span>{item.title}</span>
                            {item.badge ? (
                                <span className="ml-auto rounded bg-sidebar-accent px-1.5 py-0.5 text-[10px] font-semibold tracking-wider uppercase">
                                    {item.badge}
                                </span>
                            ) : null}
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            ))}
        </SidebarMenu>
    );
}

export function AppSidebar() {
    const { currentTeam, teams = [], isSuperAdmin, hasDocker } = usePage().props;
    const { favorites } = useFavorites();
    const { state } = useSidebar();
    const isMobile = useIsMobile();

    const switchProject = (ulid: string) => {
        if (currentTeam?.ulid === ulid) {
            router.visit(dashboard().url);
            return;
        }
        router.put(
            '/current-team',
            { team: ulid },
            { onSuccess: () => router.visit(dashboard().url) },
        );
    };

    const accountItems: Item[] = [
        ...(currentTeam
            ? [
                  {
                      title: 'Costs',
                      href: '/costs',
                      icon: DollarSign,
                  },
                  {
                      title: 'Billing',
                      href: `/teams/${currentTeam.ulid}/billing`,
                      icon: CreditCard,
                  },
                  {
                      title: 'Team Settings',
                      href: `/teams/${currentTeam.ulid}/settings`,
                      icon: Settings,
                  },
              ]
            : []),
        {
            title: 'Documentation',
            href: '/docs',
            icon: BookOpen,
        },
        {
            title: 'API Reference',
            href: '/docs/api',
            icon: FileText,
        },
        ...(isSuperAdmin
            ? [
                  {
                      title: 'Super Admin',
                      href: '/admin',
                      icon: ShieldCheck,
                  },
              ]
            : []),
    ];

    return (
        <Sidebar collapsible="icon" variant="sidebar">
            <SidebarHeader className="border-b border-sidebar-border pb-2">
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link
                                href={dashboard()}
                                prefetch
                                aria-label="Upentra dashboard"
                            >
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent className="gap-0.5 py-2">
                {/* WORKSPACE */}
                <SidebarGroup className="px-2 py-1">
                    <SidebarGroupLabel className="text-[12px] font-semibold tracking-wider text-sidebar-foreground/65 uppercase">
                        Workspace
                    </SidebarGroupLabel>
                    <NavItems items={homeItems} />
                </SidebarGroup>

                {/* PROJECTS */}
                <SidebarGroup className="px-2 py-1">
                    <SidebarGroupLabel className="text-[12px] font-semibold tracking-wider text-sidebar-foreground/65 uppercase">
                        Projects
                    </SidebarGroupLabel>
                    <SidebarMenu>
                        <SidebarMenuItem>
                            <DropdownMenu>
                                <DropdownMenuTrigger asChild>
                                    <SidebarMenuButton
                                        tooltip={{
                                            children:
                                                currentTeam?.name ?? 'Projects',
                                        }}
                                        className="h-9 text-[15px] data-[state=open]:bg-sidebar-accent"
                                        data-test="sidebar-project-switcher"
                                    >
                                        <Folder className="size-5 opacity-75" />
                                        <span className="truncate">
                                            {currentTeam?.name ??
                                                'Select a project'}
                                        </span>
                                        <ChevronsUpDown className="ml-auto size-4 opacity-70" />
                                    </SidebarMenuButton>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent
                                    className="w-(--radix-dropdown-menu-trigger-width) min-w-56 rounded-lg"
                                    align="start"
                                    side={
                                        !isMobile && state === 'collapsed'
                                            ? 'right'
                                            : 'bottom'
                                    }
                                >
                                    <DropdownMenuLabel className="text-xs text-muted-foreground">
                                        Projects
                                    </DropdownMenuLabel>
                                    {teams.map((t) => (
                                        <DropdownMenuItem
                                            key={t.ulid}
                                            onSelect={() =>
                                                switchProject(t.ulid)
                                            }
                                        >
                                            <Folder className="size-4 opacity-75" />
                                            <span className="truncate">
                                                {t.name}
                                            </span>
                                            {currentTeam?.ulid === t.ulid ? (
                                                <Check className="ml-auto size-4" />
                                            ) : null}
                                        </DropdownMenuItem>
                                    ))}
                                    <DropdownMenuSeparator />
                                    <DropdownMenuItem asChild>
                                        <Link href="/teams/create">
                                            <span className="flex size-4 shrink-0 items-center justify-center rounded bg-primary text-primary-foreground">
                                                <Plus className="size-3 text-primary-foreground" />
                                            </span>
                                            <span>New Project</span>
                                        </Link>
                                    </DropdownMenuItem>
                                </DropdownMenuContent>
                            </DropdownMenu>
                        </SidebarMenuItem>
                    </SidebarMenu>
                </SidebarGroup>

                {/* FAVORITES */}
                <SidebarGroup className="px-2 py-1">
                    <SidebarGroupLabel className="text-[12px] font-semibold tracking-wider text-sidebar-foreground/65 uppercase">
                        Favorites
                    </SidebarGroupLabel>
                    <SidebarMenu>
                        {favorites.length === 0 ? (
                            <SidebarMenuItem>
                                <div className="flex items-center gap-2 px-2 py-1.5 text-sm text-sidebar-foreground/60 group-data-[collapsible=icon]:hidden">
                                    <Star className="size-5 shrink-0" />
                                    <span>Star your favorite</span>
                                </div>
                            </SidebarMenuItem>
                        ) : (
                            favorites.map((fav) => (
                                <SidebarMenuItem key={fav.id}>
                                    <SidebarMenuButton
                                        asChild
                                        tooltip={{ children: fav.title }}
                                        className="h-9 text-[15px]"
                                    >
                                        <Link href={fav.href}>
                                            <Star className="size-5 fill-amber-400 text-amber-400" />
                                            <span className="truncate">
                                                {fav.title}
                                            </span>
                                        </Link>
                                    </SidebarMenuButton>
                                </SidebarMenuItem>
                            ))
                        )}
                    </SidebarMenu>
                </SidebarGroup>

                {/* INFRASTRUCTURE */}
                <SidebarGroup className="px-2 py-1">
                    <SidebarGroupLabel className="text-[12px] font-semibold tracking-wider text-sidebar-foreground/65 uppercase">
                        Infrastructure
                    </SidebarGroupLabel>
                    <NavItems
                        items={
                            hasDocker
                                ? [
                                      ...infrastructureItems,
                                      // Once a server of the team has Docker Engine.
                                      {
                                          title: 'Docker',
                                          href: '/docker',
                                          icon: Container,
                                      },
                                  ]
                                : infrastructureItems
                        }
                    />
                </SidebarGroup>

                {/* MARKETPLACE */}
                <SidebarGroup className="px-2 py-1">
                    <SidebarGroupLabel className="text-[12px] font-semibold tracking-wider text-sidebar-foreground/65 uppercase">
                        Marketplace
                    </SidebarGroupLabel>
                    <NavItems items={marketplaceItems} />
                </SidebarGroup>

                {/* OPERATIONS */}
                <SidebarGroup className="px-2 py-1">
                    <SidebarGroupLabel className="text-[12px] font-semibold tracking-wider text-sidebar-foreground/65 uppercase">
                        Operations
                    </SidebarGroupLabel>
                    <NavItems items={operationsItems} />
                </SidebarGroup>

                {/* MANAGEMENT */}
                <SidebarGroup className="mt-auto px-2 py-1">
                    <SidebarGroupLabel className="text-[12px] font-semibold tracking-wider text-sidebar-foreground/65 uppercase">
                        Management
                    </SidebarGroupLabel>
                    <NavItems items={accountItems} />
                </SidebarGroup>
            </SidebarContent>
        </Sidebar>
    );
}
