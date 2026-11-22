import {
    Activity,
    Box,
    ChartLine,
    Database,
    Factory,
    FileCode,
    Ghost,
    Kanban,
    LayoutDashboard,
    Megaphone,
    MessageCircle,
    MessagesSquare,
    Newspaper,
    PenTool,
    Receipt,
    Search,
    Table,
    Workflow,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { cn } from '@/lib/utils';

/** Lucide icons a template may name. Anything else falls back to a box. */
export const TEMPLATE_ICONS: Record<string, LucideIcon> = {
    activity: Activity,
    box: Box,
    'chart-line': ChartLine,
    database: Database,
    factory: Factory,
    'file-code': FileCode,
    ghost: Ghost,
    kanban: Kanban,
    'layout-dashboard': LayoutDashboard,
    megaphone: Megaphone,
    'message-circle': MessageCircle,
    'messages-square': MessagesSquare,
    newspaper: Newspaper,
    'pen-tool': PenTool,
    receipt: Receipt,
    search: Search,
    table: Table,
    workflow: Workflow,
};

export function TemplateIcon({
    icon,
    className,
}: {
    icon: string | null;
    className?: string;
}) {
    if (icon && icon.startsWith('https://')) {
        return (
            <img
                src={icon}
                alt=""
                className={cn('size-6 object-contain', className)}
            />
        );
    }

    const Icon = (icon && TEMPLATE_ICONS[icon]) || Box;

    return <Icon aria-hidden className={cn('size-6', className)} />;
}
