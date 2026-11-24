import type { ReactNode } from 'react';
import { AdminNav } from '@/components/upentra/admin-nav';
import AppSidebarLayout from '@/layouts/app/app-sidebar-layout';
import type { BreadcrumbItem } from '@/types';

/**
 * Same shell as the app, with a Graphite band so super admins always know
 * they are acting on the whole platform.
 */
export default function AdminLayout({
    children,
    breadcrumbs = [],
}: {
    children: ReactNode;
    breadcrumbs?: BreadcrumbItem[];
}) {
    return (
        <AppSidebarLayout breadcrumbs={breadcrumbs}>
            <div className="flex items-center gap-2 bg-graphite px-4 py-2 text-[13px] text-white">
                <span
                    className="size-1.5 rounded-full bg-caution"
                    aria-hidden="true"
                />
                Super admin. Changes here affect every team on the platform.
            </div>
            <AdminNav />
            {children}
        </AppSidebarLayout>
    );
}
