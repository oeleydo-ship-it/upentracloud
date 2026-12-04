import { Link, router } from '@inertiajs/react';
import { Bell } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { timeAgo } from '@/components/upentra/alert-badges';
import { NoticeSeverityBadge } from '@/components/upentra/notice-severity';
import { jsonRequest, pollJson } from '@/lib/json-request';
import { cn } from '@/lib/utils';
import type { Notice } from '@/types/inbox';

type Summary = { unread: number; items: Notice[] };

/** In-app notifications for the current project: every event, refreshed every minute. */
export function AlertBell() {
    const [summary, setSummary] = useState<Summary | null>(null);

    const load = useCallback(() => {
        pollJson<Summary>('/notifications/summary')
            .then(setSummary)
            .catch(() => undefined);
    }, []);

    useEffect(() => {
        load();
        const timer = window.setInterval(load, 60_000);
        // Refresh after visits that change something (acknowledging an alert, reading notices).
        const off = router.on('finish', (event) => {
            if (event.detail.visit.method !== 'get') {
                load();
            }
        });

        return () => {
            window.clearInterval(timer);
            off();
        };
    }, [load]);

    const markAllRead = () =>
        jsonRequest('POST', '/notifications/read', { all: true })
            .then(load)
            .catch(() => undefined);

    const open = (n: Notice) => {
        if (!n.read) {
            void jsonRequest('POST', '/notifications/read', {
                ids: [n.ulid],
            }).then(load);
        }
    };

    const count = summary?.unread ?? 0;

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    variant="ghost"
                    size="icon"
                    className="relative"
                    aria-label={
                        count > 0
                            ? `Notifications: ${count} unread`
                            : 'Notifications: none unread'
                    }
                >
                    <Bell className="size-4" />
                    {count > 0 ? (
                        <span className="absolute -top-0.5 -right-0.5 flex min-w-4 items-center justify-center rounded-full bg-red-500 px-1 text-[10px] leading-4 font-semibold text-white">
                            {count > 99 ? '99+' : count}
                        </span>
                    ) : null}
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="w-96">
                <DropdownMenuLabel className="flex items-center justify-between">
                    <span>Notifications</span>
                    {count > 0 ? (
                        <button
                            type="button"
                            onClick={(e) => {
                                e.preventDefault();
                                void markAllRead();
                            }}
                            className="text-xs font-normal text-primary hover:underline"
                        >
                            Mark all read
                        </button>
                    ) : null}
                </DropdownMenuLabel>
                <DropdownMenuSeparator />
                {summary && summary.items.length > 0 ? (
                    summary.items.map((n) => (
                        <DropdownMenuItem key={n.ulid} asChild>
                            <Link
                                href={n.url ?? '/notifications'}
                                onClick={() => open(n)}
                                className={cn(
                                    'flex cursor-pointer flex-col items-start gap-1',
                                    !n.read && 'bg-primary/5',
                                )}
                            >
                                <span className="flex w-full items-center gap-2">
                                    <NoticeSeverityBadge
                                        severity={n.severity}
                                    />
                                    {!n.read ? (
                                        <span
                                            className="size-1.5 rounded-full bg-primary"
                                            aria-label="Unread"
                                        />
                                    ) : null}
                                    <span className="ml-auto text-[11px] text-muted-foreground">
                                        {timeAgo(n.createdAt)}
                                    </span>
                                </span>
                                <span className="text-sm leading-snug">
                                    {n.title}
                                </span>
                            </Link>
                        </DropdownMenuItem>
                    ))
                ) : (
                    <p className="px-2 py-4 text-center text-xs text-muted-foreground">
                        No notifications yet.
                    </p>
                )}
                <DropdownMenuSeparator />
                <div className="grid grid-cols-2">
                    <DropdownMenuItem asChild>
                        <Link
                            href="/notifications"
                            className="cursor-pointer justify-center text-sm font-medium text-primary"
                        >
                            All notifications
                        </Link>
                    </DropdownMenuItem>
                    <DropdownMenuItem asChild>
                        <Link
                            href="/alerts"
                            className="cursor-pointer justify-center text-sm font-medium text-primary"
                        >
                            Alert center
                        </Link>
                    </DropdownMenuItem>
                </div>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
