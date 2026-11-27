import { Link, router, usePage } from '@inertiajs/react';
import {
    AppWindow,
    BookOpen,
    CreditCard,
    Database,
    Folder,
    Globe,
    HardDrive,
    LayoutGrid,
    type LucideIcon,
    Plus,
    Server,
    Settings,
    ShieldCheck,
    Star,
    Store,
} from 'lucide-react';
import AppLogo from '@/components/app-logo';
import { NavUser } from '@/components/nav-user';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarGroup,
    SidebarGroupLabel,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { useFavorites } from '@/hooks/use-favorites';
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

const coreCloudItems: Item[] = [
    { title: 'Servers', href: '/servers', icon: Server },
    { title: 'App Platform', href: '/apps', icon: AppWindow },
    { title: 'Databases', href: '/databases', icon: Database },
    { title: 'Networking & Domains', href: '/domains', icon: Globe },
    { title: 'Backups & Snapshots', href: '/backups', icon: HardDrive },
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
    const { currentTeam, teams = [], isSuperAdmin } = usePage().props;
    const { isCurrentUrl } = useCurrentUrl();
    const { favorites } = useFavorites();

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
            title: 'API Reference',
            href: '/docs/api',
            icon: BookOpen,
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
                <SidebarGroup className="px-2 py-1">
                    <NavItems items={homeItems} />
                </SidebarGroup>

                {/* PROJECTS */}
                <SidebarGroup className="px-2 py-1">
                    <SidebarGroupLabel className="text-[12px] font-semibold tracking-wider text-sidebar-foreground/65 uppercase">
                        Projects
                    </SidebarGroupLabel>
                    <SidebarMenu>
                        <SidebarMenuItem>
                            <SidebarMenuButton
                                asChild
                                tooltip={{ children: 'New Project' }}
                                className="h-9 text-[15px]"
                            >
                                <Link href="/teams/create">
                                    <span className="flex size-5 shrink-0 items-center justify-center rounded bg-primary text-primary-foreground">
                                        <Plus className="size-3.5" />
                                    </span>
                                    <span>New Project</span>
                                </Link>
                            </SidebarMenuButton>
                        </SidebarMenuItem>
                        {teams.map((t) => {
                            const active =
                                currentTeam?.ulid === t.ulid &&
                                isCurrentUrl(dashboard().url);
                            return (
                                <SidebarMenuItem key={t.ulid}>
                                    <SidebarMenuButton
                                        isActive={active}
                                        tooltip={{ children: t.name }}
                                        onClick={() => switchProject(t.ulid)}
                                        className="h-9 text-[15px]"
                                    >
                                        <Folder className="size-5 opacity-75" />
                                        <span className="truncate">
                                            {t.name}
                                        </span>
                                    </SidebarMenuButton>
                                </SidebarMenuItem>
                            );
                        })}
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

                {/* CORE CLOUD */}
                <SidebarGroup className="px-2 py-1">
                    <SidebarGroupLabel className="text-[12px] font-semibold tracking-wider text-sidebar-foreground/65 uppercase">
                        Core Cloud
                    </SidebarGroupLabel>
                    <NavItems items={coreCloudItems} />
                </SidebarGroup>

                {/* MARKETPLACE */}
                <SidebarGroup className="px-2 py-1">
                    <SidebarGroupLabel className="text-[12px] font-semibold tracking-wider text-sidebar-foreground/65 uppercase">
                        Marketplace
                    </SidebarGroupLabel>
                    <NavItems items={marketplaceItems} />
                </SidebarGroup>

                {/* ACCOUNT */}
                <SidebarGroup className="mt-auto px-2 py-1">
                    <SidebarGroupLabel className="text-[12px] font-semibold tracking-wider text-sidebar-foreground/65 uppercase">
                        Account
                    </SidebarGroupLabel>
                    <NavItems items={accountItems} />
                </SidebarGroup>
            </SidebarContent>

            <SidebarFooter className="border-t border-sidebar-border">
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
