import { Link, usePage } from '@inertiajs/react';
import {
    CreditCard,
    Layers,
    Percent,
    TrendingUp,
    Database,
    Globe,
    LayoutGrid,
    type LucideIcon,
    Server,
    Settings,
    ShieldCheck,
    Store,
    AppWindow,
    Cloud,
} from 'lucide-react';
import AppLogo from '@/components/app-logo';
import { NavUser } from '@/components/nav-user';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarGroup,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { TeamSwitcher } from '@/components/upentra/team-switcher';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { dashboard } from '@/routes';

type Item = {
    title: string;
    href: string;
    icon: LucideIcon;
    /** Phase in which this area ships; shown as "Coming soon" until then. */
    comingSoon?: boolean;
};

const workItems: Item[] = [
    { title: 'Dashboard', href: dashboard().url, icon: LayoutGrid },
    { title: 'Servers', href: '/servers', icon: Server },
    { title: 'Apps', href: '/apps', icon: AppWindow },
    { title: 'Databases', href: '/databases', icon: Database },
    { title: 'Domains', href: '#', icon: Globe, comingSoon: true },
    { title: 'Marketplace', href: '/marketplace', icon: Store },
];

function NavItems({ items }: { items: Item[] }) {
    const { isCurrentUrl } = useCurrentUrl();

    return (
        <SidebarMenu>
            {items.map((item) =>
                item.comingSoon ? (
                    <SidebarMenuItem key={item.title}>
                        <SidebarMenuButton
                            aria-disabled="true"
                            className="cursor-default opacity-55 hover:bg-transparent hover:text-sidebar-foreground"
                            tooltip={{ children: `${item.title}: coming soon` }}
                        >
                            <item.icon />
                            <span>{item.title}</span>
                            <span className="ml-auto text-[11px] text-sidebar-foreground/70">
                                Coming soon
                            </span>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                ) : (
                    <SidebarMenuItem key={item.title}>
                        <SidebarMenuButton
                            asChild
                            isActive={isCurrentUrl(item.href)}
                            tooltip={{ children: item.title }}
                        >
                            <Link href={item.href} prefetch>
                                <item.icon />
                                <span>{item.title}</span>
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                ),
            )}
        </SidebarMenu>
    );
}

export function AppSidebar() {
    const { currentTeam, isSuperAdmin } = usePage().props;

    const footerItems: Item[] = [
        ...(currentTeam
            ? [
                  {
                      title: 'Billing',
                      href: `/teams/${currentTeam.ulid}/billing`,
                      icon: CreditCard,
                  },
                  {
                      title: 'Team settings',
                      href: `/teams/${currentTeam.ulid}/settings`,
                      icon: Settings,
                  },
              ]
            : []),
        ...(isSuperAdmin
            ? [
                  {
                      title: 'Super admin',
                      href: '/admin/settings',
                      icon: ShieldCheck,
                  },
                  {
                      title: 'Platform providers',
                      href: '/admin/providers',
                      icon: Cloud,
                  },
                  {
                      title: 'Marketplace templates',
                      href: '/admin/templates',
                      icon: Store,
                  },
                  {
                      title: 'Plans',
                      href: '/admin/plans',
                      icon: Layers,
                  },
                  {
                      title: 'Markup',
                      href: '/admin/markup',
                      icon: Percent,
                  },
                  {
                      title: 'Revenue',
                      href: '/admin/revenue',
                      icon: TrendingUp,
                  },
              ]
            : []),
    ];

    return (
        <Sidebar collapsible="icon" variant="sidebar">
            <SidebarHeader className="gap-3">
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
                <TeamSwitcher />
            </SidebarHeader>

            <SidebarContent>
                <SidebarGroup className="px-2 py-1">
                    <NavItems items={workItems} />
                </SidebarGroup>
            </SidebarContent>

            <SidebarFooter>
                <NavItems items={footerItems} />
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
