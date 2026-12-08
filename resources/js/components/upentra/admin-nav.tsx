import { Link, usePage } from '@inertiajs/react';
import { cn } from '@/lib/utils';

const items: { title: string; href: string }[] = [
    { title: 'Overview', href: '/admin/health' },
    { title: 'Users', href: '/admin/users' },
    { title: 'Servers', href: '/admin/servers' },
    { title: 'Deployments', href: '/admin/deployments' },
    { title: 'Build machines', href: '/admin/build-machines' },
    { title: 'Subscriptions', href: '/admin/subscriptions' },
    { title: 'Revenue', href: '/admin/revenue' },
    { title: 'Logs', href: '/admin/logs' },
    { title: 'Plans', href: '/admin/plans' },
    { title: 'Markup', href: '/admin/markup' },
    { title: 'Templates', href: '/admin/templates' },
    { title: 'Providers', href: '/admin/providers' },
    { title: 'Settings', href: '/admin/settings' },
];

/** The admin area's own navigation, under the Graphite band. */
export function AdminNav() {
    const { url } = usePage();
    const path = url.split('?')[0];

    return (
        <nav
            aria-label="Admin"
            className="flex [scrollbar-width:none] gap-1 overflow-x-auto border-b px-4 lg:px-6"
        >
            {items.map((item) => {
                const active =
                    path === item.href || path.startsWith(`${item.href}/`);

                return (
                    <Link
                        key={item.href}
                        href={item.href}
                        aria-current={active ? 'page' : undefined}
                        className={cn(
                            '-mb-px border-b-2 px-3 py-2.5 text-sm whitespace-nowrap',
                            active
                                ? 'border-foreground font-medium text-foreground'
                                : 'border-transparent text-muted-foreground hover:text-foreground',
                        )}
                    >
                        {item.title}
                    </Link>
                );
            })}
        </nav>
    );
}
