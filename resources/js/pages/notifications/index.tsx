import { Head, Link, router, usePage } from '@inertiajs/react';
import { BellOff, CheckCheck } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { timeAgo } from '@/components/upentra/alert-badges';
import { NoticeSeverityBadge } from '@/components/upentra/notice-severity';
import { Pager, type Paged } from '@/components/upentra/pager';
import { cn } from '@/lib/utils';
import type { Notice, NoticeSeverity } from '@/types/inbox';

type Filters = { show: 'all' | 'unread'; severity: NoticeSeverity | null };

export default function NotificationsIndex({
    notices,
    filters,
    unread,
}: {
    notices: Paged<Notice>;
    filters: Filters;
    unread: number;
}) {
    const { currentTeam } = usePage().props;

    const visit = (next: Partial<Filters>) => {
        const f = { ...filters, ...next };
        router.get(
            '/notifications',
            {
                ...(f.show !== 'all' ? { show: f.show } : {}),
                ...(f.severity ? { severity: f.severity } : {}),
            },
            { preserveScroll: true, preserveState: true },
        );
    };

    const markRead = (ids: string[] | 'all') =>
        router.post(
            '/notifications/read',
            ids === 'all' ? { all: true } : { ids },
            { preserveScroll: true },
        );

    return (
        <>
            <Head title="Notifications" />
            <div className="mx-auto flex w-full max-w-[1000px] flex-1 flex-col gap-5 p-6 lg:p-10">
                <header className="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight">
                            Notifications
                        </h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Everything that happened in this project:
                            deployments, servers, alerts, certificates and
                            backups.{' '}
                            {unread > 0 ? `${unread} unread.` : 'All read.'}
                        </p>
                    </div>
                    <div className="flex gap-2">
                        {currentTeam ? (
                            <Button variant="outline" size="sm" asChild>
                                <Link
                                    href={`/teams/${currentTeam.ulid}/notifications`}
                                >
                                    <BellOff className="mr-1.5 size-3.5" />
                                    Email, SMS &amp; muting
                                </Link>
                            </Button>
                        ) : null}
                        {unread > 0 ? (
                            <Button size="sm" onClick={() => markRead('all')}>
                                <CheckCheck className="mr-1.5 size-3.5" />
                                Mark all read
                            </Button>
                        ) : null}
                    </div>
                </header>

                <div className="flex flex-wrap items-center gap-2">
                    {(['all', 'unread'] as const).map((s) => (
                        <button
                            key={s}
                            type="button"
                            aria-pressed={filters.show === s}
                            onClick={() => visit({ show: s })}
                            className={cn(
                                'rounded-full border px-3 py-1 text-xs font-medium text-muted-foreground',
                                filters.show === s &&
                                    'border-primary bg-primary text-primary-foreground',
                            )}
                        >
                            {s === 'all' ? 'All' : 'Unread'}
                        </button>
                    ))}
                    <select
                        value={filters.severity ?? ''}
                        onChange={(e) =>
                            visit({
                                severity:
                                    (e.target.value as NoticeSeverity) || null,
                            })
                        }
                        aria-label="Severity"
                        className="h-8 rounded-md border border-input bg-background px-2 text-sm"
                    >
                        <option value="">Any severity</option>
                        <option value="critical">Critical</option>
                        <option value="warning">Warning</option>
                        <option value="info">Info</option>
                    </select>
                </div>

                {notices.data.length === 0 ? (
                    <div className="rounded-xl border border-dashed p-10 text-center text-sm text-muted-foreground">
                        Nothing here.
                    </div>
                ) : (
                    <ul className="divide-y overflow-hidden rounded-xl border bg-card shadow-2xs">
                        {notices.data.map((n) => (
                            <li
                                key={n.ulid}
                                className={cn(
                                    'flex items-start gap-3 px-4 py-3',
                                    !n.read && 'bg-primary/5',
                                )}
                            >
                                <div className="min-w-0 flex-1">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <NoticeSeverityBadge
                                            severity={n.severity}
                                        />
                                        {n.url ? (
                                            <Link
                                                href={n.url}
                                                onClick={() =>
                                                    !n.read &&
                                                    markRead([n.ulid])
                                                }
                                                className="font-medium hover:text-primary hover:underline"
                                            >
                                                {n.title}
                                            </Link>
                                        ) : (
                                            <span className="font-medium">
                                                {n.title}
                                            </span>
                                        )}
                                    </div>
                                    {n.body ? (
                                        <p className="mt-0.5 text-xs text-muted-foreground">
                                            {n.body}
                                        </p>
                                    ) : null}
                                </div>
                                <div className="flex shrink-0 flex-col items-end gap-1">
                                    <time
                                        dateTime={n.createdAt}
                                        title={new Date(
                                            n.createdAt,
                                        ).toLocaleString()}
                                        className="text-xs text-muted-foreground"
                                    >
                                        {timeAgo(n.createdAt)}
                                    </time>
                                    {!n.read ? (
                                        <button
                                            type="button"
                                            onClick={() => markRead([n.ulid])}
                                            className="text-xs text-primary hover:underline"
                                        >
                                            Mark read
                                        </button>
                                    ) : null}
                                </div>
                            </li>
                        ))}
                    </ul>
                )}

                <Pager meta={notices.meta} />
            </div>
        </>
    );
}

NotificationsIndex.layout = {
    breadcrumbs: [{ title: 'Notifications', href: '/notifications' }],
};
