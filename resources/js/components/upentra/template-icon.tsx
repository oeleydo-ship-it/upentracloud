import {
    Activity,
    Blocks,
    BookOpen,
    Box,
    Briefcase,
    ChartLine,
    Contact,
    Clock,
    Database,
    Droplet,
    Factory,
    FileCode,
    FileText,
    Ghost,
    Globe,
    Handshake,
    HeartPulse,
    Kanban,
    LayoutDashboard,
    Mail,
    Megaphone,
    MessageCircle,
    MessagesSquare,
    Newspaper,
    PenTool,
    Receipt,
    Search,
    Send,
    Table,
    Users,
    Workflow,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

/** Lucide icons a template may name. Anything else falls back to a box. */
export const TEMPLATE_ICONS: Record<string, LucideIcon> = {
    activity: Activity,
    blocks: Blocks,
    'book-open': BookOpen,
    box: Box,
    briefcase: Briefcase,
    'chart-line': ChartLine,
    clock: Clock,
    contact: Contact,
    database: Database,
    droplet: Droplet,
    factory: Factory,
    'file-code': FileCode,
    'file-text': FileText,
    ghost: Ghost,
    globe: Globe,
    handshake: Handshake,
    'heart-pulse': HeartPulse,
    kanban: Kanban,
    'layout-dashboard': LayoutDashboard,
    mail: Mail,
    megaphone: Megaphone,
    'message-circle': MessageCircle,
    'messages-square': MessagesSquare,
    newspaper: Newspaper,
    'pen-tool': PenTool,
    receipt: Receipt,
    search: Search,
    send: Send,
    table: Table,
    users: Users,
    workflow: Workflow,
};

function BrandSvg({
    bg,
    fg = '#FFFFFF',
    children,
    className,
}: {
    bg: string;
    fg?: string;
    children: ReactNode;
    className?: string;
}) {
    return (
        <svg
            viewBox="0 0 32 32"
            fill="none"
            aria-hidden
            className={cn('size-6 shrink-0 rounded-md', className)}
        >
            <rect width="32" height="32" rx="7" fill={bg} />
            <g fill={fg} stroke={fg}>
                {children}
            </g>
        </svg>
    );
}

export const BRAND_ICONS: Record<string, (className?: string) => ReactNode> = {
    wordpress: (className) => (
        <BrandSvg bg="#21759B" className={className}>
            <circle cx="16" cy="16" r="10.5" fill="none" strokeWidth="1.8" />
            <path
                d="M9.2 11.8l3.5 10.2 2.4-6.7-2.2-5.6h-2.1m5.3 0l2.4 6.5 2.4-6.5h-2m3.4 2.1l-3 8.1 3.3-1.9a8.5 8.5 0 00-.3-6.2z"
                fill="none"
                strokeWidth="1.5"
                strokeLinecap="round"
                strokeLinejoin="round"
            />
        </BrandSvg>
    ),
    ghost: (className) => (
        <BrandSvg bg="#15171A" className={className}>
            <rect x="8" y="8" width="6" height="4" rx="1" stroke="none" />
            <rect x="16" y="8" width="8" height="4" rx="1" stroke="none" />
            <rect x="8" y="14" width="16" height="4" rx="1" stroke="none" />
            <rect x="8" y="20" width="10" height="4" rx="1" stroke="none" />
            <rect x="20" y="20" width="4" height="4" rx="1" stroke="none" />
        </BrandSvg>
    ),
    directus: (className) => (
        <BrandSvg bg="#6644FF" className={className}>
            <path
                d="M11 9.5c3.5-1.5 7.5-.5 10.5 2.5 2 2 2.8 4.5 2.2 6.8-.5 2-2.2 3.2-4.2 3.2H12l-3.5-3.5c2-1.8 2.5-4.5 1.2-6.8l1.3-2.2z"
                stroke="none"
            />
        </BrandSvg>
    ),
    strapi: (className) => (
        <BrandSvg bg="#4945FF" className={className}>
            <path
                d="M11 8h13v13l-5-5v-3h-3l-5-5zm5 8v8l-5-5v-3h5z"
                stroke="none"
            />
        </BrandSvg>
    ),
    flarum: (className) => (
        <BrandSvg bg="#E7672E" className={className}>
            <path
                d="M9 8h15l-3 4.5H13v3h6.5l-2.5 4H13v5.5L9 22V8z"
                stroke="none"
            />
        </BrandSvg>
    ),
    n8n: (className) => (
        <BrandSvg bg="#EA4B71" className={className}>
            <circle cx="9.5" cy="16" r="2.6" fill="none" strokeWidth="2" />
            <circle cx="16.5" cy="11" r="2.6" fill="none" strokeWidth="2" />
            <circle cx="22.5" cy="16" r="2.6" fill="none" strokeWidth="2" />
            <circle cx="16.5" cy="21" r="2.6" fill="none" strokeWidth="2" />
            <path
                d="M12 14.5l2.2-1.8M12 17.5l2.2 1.8M19 12.5l1.6 1.5M19 19.5l1.6-1.5"
                fill="none"
                strokeWidth="1.8"
                strokeLinecap="round"
            />
        </BrandSvg>
    ),
    mautic: (className) => (
        <BrandSvg bg="#4E5D9D" className={className}>
            <path
                d="M8.5 23V10l7.5 7 7.5-7v13h-3.2v-6.5l-4.3 4-4.3-4V23H8.5z"
                stroke="none"
            />
        </BrandSvg>
    ),
    plausible: (className) => (
        <BrandSvg bg="#5850EC" className={className}>
            <path
                d="M11 24V9h5.8c3.6 0 6.2 2.2 6.2 5.4 0 3.2-2.6 5.4-6.2 5.4H14.5V24H11zm3.5-7.4h2.1c1.7 0 2.8-.9 2.8-2.2s-1.1-2.2-2.8-2.2h-2.1v4.4z"
                stroke="none"
            />
        </BrandSvg>
    ),
    nocodb: (className) => (
        <BrandSvg bg="#2A5AF5" className={className}>
            <rect x="8" y="8" width="7" height="7" rx="1.5" stroke="none" />
            <rect x="17" y="8" width="7" height="7" rx="1.5" stroke="none" opacity="0.7" />
            <rect x="8" y="17" width="7" height="7" rx="1.5" stroke="none" opacity="0.7" />
            <rect x="17" y="17" width="7" height="7" rx="1.5" stroke="none" />
        </BrandSvg>
    ),
    appsmith: (className) => (
        <BrandSvg bg="#F86A2B" className={className}>
            <path
                d="M16 7l8.5 17H20l-4-8.2L12 24H7.5L16 7z"
                stroke="none"
            />
        </BrandSvg>
    ),
    chatwoot: (className) => (
        <BrandSvg bg="#1F93FF" className={className}>
            <path
                d="M16 7.5c-4.7 0-8.5 3.6-8.5 8 0 1.9.7 3.6 1.9 5L8 24.5l4.4-1.2c1.1.5 2.3.7 3.6.7 4.7 0 8.5-3.6 8.5-8s-3.8-8.5-8.5-8.5z"
                stroke="none"
            />
        </BrandSvg>
    ),
    'invoice-ninja': (className) => (
        <BrandSvg bg="#1D2229" className={className}>
            <path
                d="M9 10h14v3.5H13.5V16H21v3.5h-7.5V23H9V10z"
                stroke="none"
            />
        </BrandSvg>
    ),
    meilisearch: (className) => (
        <BrandSvg bg="#FF5CAA" className={className}>
            <path
                d="M8.5 22l3.8-12h3.4L11.9 22H8.5zm5.8 0l3.8-12h3.4L17.7 22h-3.4zm5.8 0l2.4-7.6h3.2L23.3 22h-3.2z"
                stroke="none"
            />
        </BrandSvg>
    ),
    openproject: (className) => (
        <BrandSvg bg="#1A67A3" className={className}>
            <circle cx="16" cy="16" r="7.5" fill="none" strokeWidth="3.5" />
        </BrandSvg>
    ),
    penpot: (className) => (
        <BrandSvg bg="#18181B" className={className}>
            <path
                d="M16 6.5l7 5.5v12.5H9V12l7-5.5zm0 3.6L12 13.2V21h8v-7.8L16 10.1z"
                stroke="none"
            />
        </BrandSvg>
    ),
    erpnext: (className) => (
        <BrandSvg bg="#0089FF" className={className}>
            <path
                d="M9.5 9h13v3.5h-9v2.2h7.5v3.2h-7.5v2.6h9V24h-13V9z"
                stroke="none"
            />
        </BrandSvg>
    ),
    umami: (className) => (
        <BrandSvg bg="#111827" className={className}>
            <circle cx="16" cy="16" r="8" fill="none" strokeWidth="2" />
            <path
                d="M8.5 16c0 4.1 3.4 7.5 7.5 7.5s7.5-3.4 7.5-7.5H8.5z"
                stroke="none"
            />
        </BrandSvg>
    ),
    matomo: (className) => (
        <BrandSvg bg="#3152A0" className={className}>
            <path
                d="M8 22V10h3.5l4.5 6.5L20.5 10H24v12h-3.2v-6.8l-4.8 6.8-4.8-6.8V22H8z"
                stroke="none"
            />
        </BrandSvg>
    ),
    metabase: (className) => (
        <BrandSvg bg="#509EE3" className={className}>
            <circle cx="11" cy="11" r="2" stroke="none" />
            <circle cx="16" cy="11" r="2" stroke="none" />
            <circle cx="21" cy="11" r="2" stroke="none" />
            <circle cx="11" cy="16" r="2" stroke="none" />
            <circle cx="16" cy="16" r="2" stroke="none" />
            <circle cx="21" cy="16" r="2" stroke="none" />
            <circle cx="11" cy="21" r="2" stroke="none" />
            <circle cx="21" cy="21" r="2" stroke="none" />
        </BrandSvg>
    ),
    minio: (className) => (
        <BrandSvg bg="#C72C48" className={className}>
            <path
                d="M8.5 23V9h3.2l4.3 7.5L20.3 9h3.2v14h-3V14.5L16 22l-4.5-7.5V23h-3z"
                stroke="none"
            />
        </BrandSvg>
    ),
    'uptime-kuma': (className) => (
        <BrandSvg bg="#5CDD8B" fg="#0B2E1A" className={className}>
            <circle cx="16" cy="16" r="8.5" fill="none" strokeWidth="2.2" />
            <path
                d="M11 16.5l3.2 3.2 6.8-7"
                fill="none"
                strokeWidth="2.4"
                strokeLinecap="round"
                strokeLinejoin="round"
            />
        </BrandSvg>
    ),
    gitea: (className) => (
        <BrandSvg bg="#609926" className={className}>
            <path
                d="M10 11h11v8.5a4.5 4.5 0 01-4.5 4.5H14.5A4.5 4.5 0 0110 19.5V11zm11 1.5h2a2 2 0 010 4h-2v-4z"
                stroke="none"
            />
        </BrandSvg>
    ),
    prestashop: (className) => (
        <BrandSvg bg="#DF0067" className={className}>
            <path
                d="M11 9h6.2c3.4 0 5.8 2 5.8 5.2s-2.4 5.2-5.8 5.2H14.5V24H11V9zm3.5 7.4h2.5c1.6 0 2.6-.8 2.6-2.2S18.6 12 17 12h-2.5v4.4z"
                stroke="none"
            />
        </BrandSvg>
    ),
    'modrix-commerce': (className) => (
        <BrandSvg bg="#4F46E5" className={className}>
            <path
                d="M9 23V9h3.2l3.8 6.2L19.8 9H23v14h-3.2v-8.6L16 20.4l-3.8-6V23H9z"
                stroke="none"
            />
        </BrandSvg>
    ),
    odoo: (className) => (
        <BrandSvg bg="#714B67" className={className}>
            <circle cx="11.5" cy="16" r="4" fill="none" strokeWidth="2.4" />
            <circle cx="20.5" cy="16" r="4" fill="none" strokeWidth="2.4" />
        </BrandSvg>
    ),
    woocommerce: (className) => (
        <BrandSvg bg="#7F54B3" className={className}>
            <rect x="6" y="9" width="20" height="12" rx="3" stroke="none" />
            <path d="M13 21l3 3v-3" stroke="none" />
            <path
                d="M9.5 12.5l1.2 5 1.8-3.6 1.8 3.6 1.2-5m2.5 2.5a1.6 1.6 0 103.2 0 1.6 1.6 0 10-3.2 0"
                fill="none"
                stroke="#7F54B3"
                strokeWidth="1.4"
                strokeLinecap="round"
                strokeLinejoin="round"
            />
        </BrandSvg>
    ),
    bagisto: (className) => (
        <BrandSvg bg="#0041FF" className={className}>
            <path
                d="M10 13h12l-1 11H11l-1-11zm3 0v-1.5a3 3 0 016 0V13"
                fill="none"
                strokeWidth="2"
                strokeLinejoin="round"
            />
        </BrandSvg>
    ),
    saleor: (className) => (
        <BrandSvg bg="#111827" className={className}>
            <path
                d="M11 10h13l-3 12H8l3-12z"
                fill="none"
                strokeWidth="2.2"
                strokeLinejoin="round"
            />
        </BrandSvg>
    ),
    nopcommerce: (className) => (
        <BrandSvg bg="#1F6FB2" className={className}>
            <path
                d="M8 10h2.5l2 9h9l2-6.5H12"
                fill="none"
                strokeWidth="2"
                strokeLinecap="round"
                strokeLinejoin="round"
            />
            <circle cx="14" cy="23" r="1.6" stroke="none" />
            <circle cx="20.5" cy="23" r="1.6" stroke="none" />
        </BrandSvg>
    ),
};

export function TemplateIcon({
    icon,
    slug,
    className,
}: {
    icon: string | null;
    slug?: string | null;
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

    const brandKey = (icon && BRAND_ICONS[icon] ? icon : null)
        ?? (slug && BRAND_ICONS[slug] ? slug : null);

    if (brandKey) {
        return BRAND_ICONS[brandKey](className);
    }

    const Icon = (icon && TEMPLATE_ICONS[icon]) || Box;

    return <Icon aria-hidden className={cn('size-6', className)} />;
}
