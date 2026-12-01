import { Head, Link, router } from '@inertiajs/react';
import { Info } from 'lucide-react';
import {
    Bar,
    BarChart,
    CartesianGrid,
    Legend,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';
import { cn } from '@/lib/utils';

type Source = 'upentra' | 'provider' | 'untracked';

type Row = {
    ulid: string;
    name: string;
    deleted: boolean;
    mode: string;
    modeLabel: string;
    provider: string | null;
    size: string | null;
    region: string | null;
    source: Source;
    hourly: number | null;
    monthly: number | null;
    hours: number;
    toDate: number | null;
    projected: number | null;
    bandwidthBytes: number;
};

type Month = {
    period: string;
    isCurrent: boolean;
    servers: Row[];
    totals: {
        billedToDate: number;
        billedProjected: number;
        providerToDate: number;
        providerProjected: number;
        plan: number | null;
    };
};

type Balance = {
    monthToDateUsage: string;
    accountBalance: string;
    monthToDateBalance: string;
    generatedAt: string | null;
} | null;

const money = (v: number | null | undefined) =>
    v === null || v === undefined
        ? '—'
        : v.toLocaleString(undefined, { style: 'currency', currency: 'USD' });

const monthLabel = (period: string) =>
    new Date(`${period}-01T00:00:00Z`).toLocaleDateString(undefined, {
        month: 'long',
        year: 'numeric',
        timeZone: 'UTC',
    });

function bytes(n: number): string {
    if (n <= 0) {
        return '—';
    }
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    let v = n;
    let i = 0;
    while (v >= 1024 && i < units.length - 1) {
        v /= 1024;
        i++;
    }
    return `${v.toFixed(i === 0 ? 0 : 1)} ${units[i]}`;
}

const SOURCE: Record<Source, { label: string; className: string }> = {
    upentra: {
        label: 'Billed by Upentra',
        className: 'bg-primary/10 text-primary',
    },
    provider: {
        label: 'Your provider (estimate)',
        className: 'bg-amber-500/15 text-amber-700 dark:text-amber-400',
    },
    untracked: {
        label: 'Not tracked',
        className: 'bg-muted text-muted-foreground',
    },
};

function Stat({
    label,
    value,
    hint,
}: {
    label: string;
    value: string;
    hint: string;
}) {
    return (
        <div className="rounded-xl border bg-card p-4 shadow-2xs">
            <div className="text-xs text-muted-foreground">{label}</div>
            <div className="mt-1 text-2xl font-bold tracking-tight tabular-nums">
                {value}
            </div>
            <div className="mt-0.5 text-xs text-muted-foreground">{hint}</div>
        </div>
    );
}

export default function CostsIndex({
    month,
    history,
    periods,
    digitalOcean,
    teamUlid,
}: {
    month: Month;
    history: Array<{ period: string; billed: number; provider: number }>;
    periods: string[];
    digitalOcean: Array<{ name: string; balance: Balance }>;
    teamUlid: string;
}) {
    const t = month.totals;

    return (
        <>
            <Head title="Costs" />
            <div className="mx-auto flex w-full max-w-[1300px] flex-1 flex-col gap-6 p-6 lg:p-10">
                <header className="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight">
                            Costs
                        </h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            What this project&apos;s servers cost, per calendar
                            month (UTC).
                        </p>
                    </div>
                    <label className="flex items-center gap-2 text-sm text-muted-foreground">
                        Month
                        <select
                            value={month.period}
                            onChange={(e) =>
                                router.get(
                                    '/costs',
                                    { month: e.target.value },
                                    { preserveScroll: true },
                                )
                            }
                            className="h-9 rounded-md border border-input bg-background px-2 text-sm text-foreground"
                        >
                            {periods.map((p) => (
                                <option key={p} value={p}>
                                    {monthLabel(p)}
                                </option>
                            ))}
                        </select>
                    </label>
                </header>

                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <Stat
                        label={
                            month.isCurrent
                                ? 'Billed by Upentra so far'
                                : 'Billed by Upentra'
                        }
                        value={money(t.billedToDate)}
                        hint="Managed servers, from usage records"
                    />
                    <Stat
                        label={
                            month.isCurrent
                                ? 'Your provider accounts so far'
                                : 'Your provider accounts'
                        }
                        value={money(t.providerToDate)}
                        hint="Estimated from list prices"
                    />
                    <Stat
                        label="Projected for the month"
                        value={money(t.billedProjected + t.providerProjected)}
                        hint={
                            month.isCurrent
                                ? 'If running servers keep running'
                                : 'Month is over'
                        }
                    />
                    <Stat
                        label="Plan"
                        value={t.plan === null ? 'Free' : money(t.plan)}
                        hint="Subscription, per month"
                    />
                </div>

                {digitalOcean.length > 0 ? (
                    <section
                        aria-labelledby="do-title"
                        className="rounded-xl border bg-card p-4 shadow-2xs"
                    >
                        <h2 id="do-title" className="text-sm font-semibold">
                            DigitalOcean (reported by DigitalOcean)
                        </h2>
                        <p className="text-xs text-muted-foreground">
                            Whole-account figures: they include anything in that
                            account, not only Upentra servers. Refreshed hourly.
                        </p>
                        <ul className="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                            {digitalOcean.map((a) => (
                                <li
                                    key={a.name}
                                    className="rounded-lg border p-3 text-sm"
                                >
                                    <div className="font-medium">{a.name}</div>
                                    {a.balance ? (
                                        <dl className="mt-1 grid grid-cols-2 gap-x-3 text-xs">
                                            <dt className="text-muted-foreground">
                                                Month-to-date usage
                                            </dt>
                                            <dd className="text-right font-semibold tabular-nums">
                                                {money(
                                                    Number(
                                                        a.balance
                                                            .monthToDateUsage,
                                                    ),
                                                )}
                                            </dd>
                                            <dt className="text-muted-foreground">
                                                Account balance
                                            </dt>
                                            <dd className="text-right tabular-nums">
                                                {money(
                                                    Number(
                                                        a.balance
                                                            .accountBalance,
                                                    ),
                                                )}
                                            </dd>
                                        </dl>
                                    ) : (
                                        <p className="mt-1 text-xs text-muted-foreground">
                                            DigitalOcean didn&apos;t return
                                            billing data for this token. A token
                                            with read access to billing is
                                            needed.
                                        </p>
                                    )}
                                </li>
                            ))}
                        </ul>
                    </section>
                ) : null}

                <section
                    aria-labelledby="history-title"
                    className="rounded-xl border bg-card p-5 shadow-2xs"
                >
                    <h2 id="history-title" className="text-sm font-semibold">
                        Last 6 months
                    </h2>
                    <div className="mt-3 h-52" aria-hidden="true">
                        <ResponsiveContainer width="100%" height="100%">
                            <BarChart
                                data={history}
                                margin={{
                                    top: 4,
                                    right: 4,
                                    bottom: 0,
                                    left: 0,
                                }}
                            >
                                <CartesianGrid
                                    stroke="var(--color-border)"
                                    vertical={false}
                                />
                                <XAxis
                                    dataKey="period"
                                    tickFormatter={(p: string) =>
                                        new Date(
                                            `${p}-01T00:00:00Z`,
                                        ).toLocaleDateString(undefined, {
                                            month: 'short',
                                            timeZone: 'UTC',
                                        })
                                    }
                                    tick={{
                                        fontSize: 11,
                                        fill: 'var(--color-muted-foreground)',
                                    }}
                                    stroke="var(--color-border)"
                                />
                                <YAxis
                                    width={48}
                                    tickFormatter={(v: number) => `$${v}`}
                                    tick={{
                                        fontSize: 11,
                                        fill: 'var(--color-muted-foreground)',
                                    }}
                                    stroke="var(--color-border)"
                                />
                                <Tooltip
                                    formatter={(v) => money(Number(v))}
                                    contentStyle={{
                                        background: 'var(--color-popover)',
                                        border: '1px solid var(--color-border)',
                                        borderRadius: 6,
                                        fontSize: 12,
                                    }}
                                />
                                <Legend wrapperStyle={{ fontSize: 12 }} />
                                <Bar
                                    dataKey="billed"
                                    name="Billed by Upentra"
                                    stackId="a"
                                    fill="var(--color-signal)"
                                    isAnimationActive={false}
                                />
                                <Bar
                                    dataKey="provider"
                                    name="Provider (estimate)"
                                    stackId="a"
                                    fill="#f59e0b"
                                    isAnimationActive={false}
                                />
                            </BarChart>
                        </ResponsiveContainer>
                    </div>
                    <p className="sr-only">
                        {history
                            .map(
                                (h) =>
                                    `${h.period}: ${money(h.billed)} billed, ${money(h.provider)} provider estimate`,
                            )
                            .join('; ')}
                    </p>
                </section>

                <section aria-labelledby="servers-title" className="space-y-3">
                    <h2 id="servers-title" className="text-base font-semibold">
                        Servers in {monthLabel(month.period)}
                    </h2>
                    {month.servers.length === 0 ? (
                        <div className="rounded-xl border border-dashed p-10 text-center text-sm text-muted-foreground">
                            No servers ran this month.
                        </div>
                    ) : (
                        <div className="overflow-x-auto rounded-xl border bg-card shadow-2xs">
                            <table className="w-full text-sm">
                                <thead className="border-b bg-muted/30 text-left text-xs text-muted-foreground">
                                    <tr>
                                        <th className="px-4 py-2.5 font-medium">
                                            Server
                                        </th>
                                        <th className="px-4 py-2.5 font-medium">
                                            Source
                                        </th>
                                        <th className="px-4 py-2.5 text-right font-medium">
                                            Hourly
                                        </th>
                                        <th className="px-4 py-2.5 text-right font-medium">
                                            Monthly
                                        </th>
                                        <th className="px-4 py-2.5 text-right font-medium">
                                            Hours
                                        </th>
                                        <th className="px-4 py-2.5 text-right font-medium">
                                            {month.isCurrent
                                                ? 'So far'
                                                : 'Total'}
                                        </th>
                                        <th className="px-4 py-2.5 text-right font-medium">
                                            Projected
                                        </th>
                                        <th className="px-4 py-2.5 text-right font-medium">
                                            Traffic
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {month.servers.map((s) => (
                                        <tr key={s.ulid}>
                                            <td className="px-4 py-2.5">
                                                {s.deleted ? (
                                                    <span className="font-medium text-muted-foreground">
                                                        {s.name} (deleted)
                                                    </span>
                                                ) : (
                                                    <Link
                                                        href={`/servers/${s.ulid}`}
                                                        className="font-medium text-primary hover:underline"
                                                    >
                                                        {s.name}
                                                    </Link>
                                                )}
                                                <div className="text-xs text-muted-foreground">
                                                    {[
                                                        s.provider ??
                                                            s.modeLabel,
                                                        s.size,
                                                        s.region?.toUpperCase(),
                                                    ]
                                                        .filter(Boolean)
                                                        .join(' · ')}
                                                </div>
                                            </td>
                                            <td className="px-4 py-2.5">
                                                <span
                                                    className={cn(
                                                        'rounded-full px-2 py-0.5 text-[11px] font-medium whitespace-nowrap',
                                                        SOURCE[s.source]
                                                            .className,
                                                    )}
                                                >
                                                    {SOURCE[s.source].label}
                                                </span>
                                            </td>
                                            <td className="px-4 py-2.5 text-right tabular-nums">
                                                {s.hourly === null
                                                    ? '—'
                                                    : `$${s.hourly.toFixed(5)}`}
                                            </td>
                                            <td className="px-4 py-2.5 text-right tabular-nums">
                                                {money(s.monthly)}
                                            </td>
                                            <td className="px-4 py-2.5 text-right tabular-nums">
                                                {s.hours}
                                            </td>
                                            <td className="px-4 py-2.5 text-right font-medium tabular-nums">
                                                {money(s.toDate)}
                                            </td>
                                            <td className="px-4 py-2.5 text-right tabular-nums">
                                                {money(s.projected)}
                                            </td>
                                            <td className="px-4 py-2.5 text-right text-xs tabular-nums">
                                                {bytes(s.bandwidthBytes)}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                    <p className="flex items-start gap-2 text-xs text-muted-foreground">
                        <Info className="mt-0.5 size-3.5 shrink-0" />
                        <span>
                            Upentra-billed amounts are the usage your invoice
                            uses. Provider estimates are started hours × the
                            hourly list price, capped at the monthly price; your
                            provider&apos;s bill can differ (credits, taxes,
                            snapshots, traffic). Invoices are on the{' '}
                            <Link
                                href={`/teams/${teamUlid}/billing`}
                                className="text-primary hover:underline"
                            >
                                Billing
                            </Link>{' '}
                            page.
                        </span>
                    </p>
                </section>
            </div>
        </>
    );
}

CostsIndex.layout = {
    breadcrumbs: [{ title: 'Costs', href: '/costs' }],
};
