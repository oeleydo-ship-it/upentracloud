import { useEffect, useState } from 'react';
import { toast } from 'sonner';
import { Badge } from '@/components/ui/badge';
import { jsonRequest } from '@/lib/json-request';
import type { Scan, SecurityAction } from './types';
import { formatDate, securityUrl } from './types';

type Page<T> = { data: T[] };

const KIND_LABELS: Record<string, string> = {
    plugin_install: 'Installed plugin',
    plugin_activate: 'Activated plugin',
    plugin_deactivate: 'Deactivated plugin',
    plugin_update: 'Updated plugin',
    theme_update: 'Updated theme',
    finding_ignore: 'Ignored a finding',
    finding_unignore: 'Reopened a finding',
};

/** Scan history and the record of security changes. Alerts go to the bell and the Alerts page. */
export function SecurityActivityPanel({
    appUlid,
    refreshKey,
}: {
    appUlid: string;
    refreshKey: number;
}) {
    const [scans, setScans] = useState<Scan[] | null>(null);
    const [actions, setActions] = useState<SecurityAction[] | null>(null);

    useEffect(() => {
        Promise.all([
            jsonRequest<Page<Scan>>('GET', securityUrl(appUlid, '/scans')),
            jsonRequest<Page<SecurityAction>>(
                'GET',
                securityUrl(appUlid, '/actions'),
            ),
        ])
            .then(([s, a]) => {
                setScans(s.data);
                setActions(a.data);
            })
            .catch((e: Error) => toast.error(e.message));
    }, [appUlid, refreshKey]);

    return (
        <div className="grid gap-6 lg:grid-cols-2">
            <section className="flex flex-col gap-3">
                <h3 className="font-medium">Scan history</h3>
                {scans === null ? (
                    <p className="text-sm text-muted-foreground">Loading…</p>
                ) : scans.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        No scans yet.
                    </p>
                ) : (
                    <ul className="flex flex-col divide-y rounded-lg border">
                        {scans.map((s) => (
                            <li
                                key={s.id}
                                className="flex flex-col gap-1 p-3 text-sm"
                            >
                                <div className="flex items-center justify-between gap-2">
                                    <span>
                                        Vulnerability scan
                                        {s.trigger === 'verify'
                                            ? ' (re-check)'
                                            : ''}
                                    </span>
                                    <Badge
                                        variant={
                                            s.status === 'failed'
                                                ? 'destructive'
                                                : 'outline'
                                        }
                                    >
                                        {s.status}
                                    </Badge>
                                </div>
                                <span className="text-xs text-muted-foreground">
                                    {formatDate(s.createdAt)}
                                    {s.durationSeconds !== null
                                        ? ` · ${s.durationSeconds}s`
                                        : ''}
                                    {s.summary?.open !== undefined
                                        ? ` · ${s.summary.open} open`
                                        : ''}
                                </span>
                                {s.error && s.status !== 'cancelled' ? (
                                    <span className="text-xs text-halt">
                                        {s.error}
                                    </span>
                                ) : null}
                            </li>
                        ))}
                    </ul>
                )}
            </section>
            <section className="flex flex-col gap-3">
                <h3 className="font-medium">Security changes</h3>
                {actions === null ? (
                    <p className="text-sm text-muted-foreground">Loading…</p>
                ) : actions.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        No changes yet.
                    </p>
                ) : (
                    <ul className="flex flex-col divide-y rounded-lg border">
                        {actions.map((a) => (
                            <li
                                key={a.id}
                                className="flex flex-col gap-1 p-3 text-sm"
                            >
                                <div className="flex items-center justify-between gap-2">
                                    <span>
                                        {KIND_LABELS[a.kind] ?? a.kind}
                                        {a.target ? `: ${a.target}` : ''}
                                    </span>
                                    <Badge
                                        variant={
                                            a.status === 'failed'
                                                ? 'destructive'
                                                : 'outline'
                                        }
                                    >
                                        {a.status}
                                    </Badge>
                                </div>
                                <span className="text-xs text-muted-foreground">
                                    {formatDate(a.createdAt)}
                                </span>
                                {a.message ? (
                                    <span className="text-xs">{a.message}</span>
                                ) : null}
                            </li>
                        ))}
                    </ul>
                )}
                <p className="text-xs text-muted-foreground">
                    Security alerts also appear in the alert bell and on the
                    Alerts page.
                </p>
            </section>
        </div>
    );
}
