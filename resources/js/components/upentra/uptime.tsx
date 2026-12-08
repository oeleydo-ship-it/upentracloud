import type { UptimeReport, UptimeStatus, UptimeSummary } from '@/types/apps';

const dot: Record<UptimeStatus, string> = {
    up: 'bg-emerald-500',
    down: 'bg-destructive',
    pending: 'bg-zinc-400',
};

const label: Record<UptimeStatus, string> = {
    up: 'Up',
    down: 'Down',
    pending: 'Not checked yet',
};

function percent(value: number | null): string {
    return value === null ? '—' : `${value.toFixed(value === 100 ? 0 : 2)}%`;
}

function ago(iso: string | null): string {
    if (!iso) {
        return 'not checked yet';
    }
    const minutes = Math.max(
        0,
        Math.round((Date.now() - new Date(iso).getTime()) / 60000),
    );
    return minutes < 1 ? 'checked just now' : `checked ${minutes} min ago`;
}

function duration(from: string, to: string | null): string {
    const minutes = Math.max(
        1,
        Math.round(
            ((to ? new Date(to).getTime() : Date.now()) -
                new Date(from).getTime()) /
                60000,
        ),
    );
    return minutes < 60
        ? `${minutes} min`
        : `${Math.floor(minutes / 60)} h ${minutes % 60} min`;
}

/** One line for the apps list: status dot, 30-day uptime and last response time. */
export function UptimeBadge({ uptime }: { uptime?: UptimeSummary }) {
    if (!uptime) {
        return null;
    }
    return (
        <span className="inline-flex items-center gap-1.5 text-xs whitespace-nowrap">
            <span
                className={`inline-block size-2 rounded-full ${dot[uptime.status]}`}
                aria-hidden
            />
            <span
                className={
                    uptime.status === 'down'
                        ? 'font-medium text-destructive'
                        : 'font-medium'
                }
            >
                {label[uptime.status]}
            </span>
            {uptime.uptime30d !== null ? (
                <span className="text-muted-foreground">
                    · {percent(uptime.uptime30d)} (30d)
                </span>
            ) : null}
            {uptime.responseMs !== null && uptime.status !== 'down' ? (
                <span className="text-muted-foreground">
                    · {uptime.responseMs} ms
                </span>
            ) : null}
        </span>
    );
}

/** The app page's Uptime card: per-address status, last 24 hours and recent incidents. */
export function UptimeCard({ uptime }: { uptime: UptimeReport }) {
    return (
        <section className="rounded-xl border bg-card p-6 shadow-2xs">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="text-base font-semibold">Uptime</h2>
                <UptimeBadge uptime={uptime} />
            </div>
            <p className="mt-1 text-xs text-muted-foreground">
                Upentra requests each address every 5 minutes and alerts the
                team after 2 failed checks in a row.
            </p>

            {uptime.domains.length === 0 ? (
                <p className="mt-4 text-sm text-muted-foreground">
                    No verified address yet. Checks start once the app has a
                    verified domain and a successful deploy.
                </p>
            ) : (
                <div className="mt-4 overflow-x-auto rounded-lg border">
                    <table className="w-full text-left text-xs">
                        <thead className="border-b bg-muted/30 text-muted-foreground">
                            <tr>
                                <th className="px-3 py-2 font-medium">
                                    Address
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    Status
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    Response
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    30 days
                                </th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {uptime.domains.map((d) => (
                                <tr key={d.hostname}>
                                    <td className="px-3 py-2.5 font-mono">
                                        {d.hostname}
                                    </td>
                                    <td className="px-3 py-2.5">
                                        <span className="inline-flex items-center gap-1.5">
                                            <span
                                                className={`inline-block size-2 rounded-full ${dot[d.status]}`}
                                                aria-hidden
                                            />
                                            {label[d.status]}
                                            {d.statusCode !== null
                                                ? ` · ${d.statusCode}`
                                                : ''}
                                        </span>
                                        <div className="text-[11px] text-muted-foreground">
                                            {d.status === 'down' && d.error
                                                ? d.error
                                                : ago(d.checkedAt)}
                                        </div>
                                    </td>
                                    <td className="px-3 py-2.5 font-mono">
                                        {d.responseMs !== null
                                            ? `${d.responseMs} ms`
                                            : '—'}
                                    </td>
                                    <td className="px-3 py-2.5 font-mono">
                                        {percent(d.uptime30d)}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}

            <div className="mt-4">
                <p className="text-xs text-muted-foreground">Last 24 hours</p>
                <div className="mt-1.5 flex h-6 items-end gap-0.5">
                    {uptime.hours.map((h) => (
                        <span
                            key={h.hour}
                            title={`${new Date(h.hour).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}: ${
                                h.upPercent === null
                                    ? 'no checks'
                                    : `${h.upPercent}% up`
                            }`}
                            className={`h-full flex-1 rounded-sm ${
                                h.upPercent === null
                                    ? 'bg-muted'
                                    : h.upPercent === 100
                                      ? 'bg-emerald-500'
                                      : h.upPercent >= 50
                                        ? 'bg-amber-500'
                                        : 'bg-destructive'
                            }`}
                        />
                    ))}
                </div>
            </div>

            {uptime.incidents.length > 0 ? (
                <div className="mt-4">
                    <p className="text-xs text-muted-foreground">
                        Recent incidents
                    </p>
                    <ul className="mt-1.5 space-y-1 text-xs">
                        {uptime.incidents.map((i) => (
                            <li key={`${i.hostname}-${i.openedAt}`}>
                                <span className="font-mono">{i.hostname}</span>{' '}
                                down {new Date(i.openedAt).toLocaleString()} for{' '}
                                {duration(i.openedAt, i.resolvedAt)}
                                {i.resolvedAt ? '' : ' (ongoing)'}
                                {i.message ? (
                                    <span className="text-muted-foreground">
                                        {' '}
                                        · {i.message}
                                    </span>
                                ) : null}
                            </li>
                        ))}
                    </ul>
                </div>
            ) : null}
        </section>
    );
}
