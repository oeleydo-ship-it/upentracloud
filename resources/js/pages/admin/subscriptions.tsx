import { Head, Link } from '@inertiajs/react';
import {
    AdminFilters,
    AdminTable,
    Cell,
    EmptyRow,
    formatDate,
    Row,
} from '@/components/upentra/admin-table';
import { Pager } from '@/components/upentra/pager';
import type { Paged } from '@/components/upentra/pager';
import { cn } from '@/lib/utils';

type SubscriptionRow = {
    team: { ulid: string; name: string };
    owner: string | null;
    plan: string;
    status: string | null;
    endsAt: string | null;
    dunning: {
        step: string;
        reason: string | null;
        since: string | null;
    } | null;
    stripeUrl: string | null;
    createdAt: string | null;
};

const states: { value: string | null; label: string }[] = [
    { value: null, label: 'All' },
    { value: 'active', label: 'Active' },
    { value: 'past_due', label: 'Past due' },
    { value: 'dunning', label: 'Unpaid' },
    { value: 'canceled', label: 'Cancelled' },
];

const statusLabels: Record<string, string> = {
    active: 'Active',
    trialing: 'Trial',
    past_due: 'Past due',
    canceled: 'Cancelled',
    incomplete: 'Incomplete',
    incomplete_expired: 'Expired',
    unpaid: 'Unpaid',
    paused: 'Paused',
};

const dunningLabels: Record<string, string> = {
    grace: 'Grace period',
    suspended: 'Servers suspended',
    deleted: 'Servers deleted',
};

function stateHref(value: string | null, q: string | null): string {
    const params = new URLSearchParams();

    if (value) {
        params.set('state', value);
    }

    if (q) {
        params.set('q', q);
    }

    const query = params.toString();

    return query ? `/admin/subscriptions?${query}` : '/admin/subscriptions';
}

export default function AdminSubscriptions({
    subscriptions,
    counts,
    filters,
}: {
    subscriptions: Paged<SubscriptionRow>;
    counts: { active: number; pastDue: number; dunning: number };
    filters: { q: string | null; state: string | null };
}) {
    const summary = [
        { label: 'Active', value: counts.active },
        { label: 'Past due', value: counts.pastDue },
        { label: 'In dunning', value: counts.dunning },
    ];

    return (
        <>
            <Head title="Subscriptions" />
            <div className="flex flex-1 flex-col gap-5 p-6 lg:p-8">
                <div>
                    <h1 className="text-3xl font-semibold tracking-tight">
                        Subscriptions
                    </h1>
                    <p className="mt-1 max-w-prose text-muted-foreground">
                        Teams with a subscription or an unpaid bill. Stripe is
                        the source of truth for invoices and refunds.
                    </p>
                </div>
                <dl className="flex flex-wrap gap-x-10 gap-y-3">
                    {summary.map((item) => (
                        <div key={item.label}>
                            <dt className="text-sm text-muted-foreground">
                                {item.label}
                            </dt>
                            <dd className="text-2xl font-semibold tabular-nums">
                                {item.value}
                            </dd>
                        </div>
                    ))}
                </dl>
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <nav aria-label="Filter" className="flex gap-1">
                        {states.map((state) => {
                            const active = filters.state === state.value;

                            return (
                                <Link
                                    key={state.label}
                                    href={stateHref(state.value, filters.q)}
                                    aria-current={active ? 'page' : undefined}
                                    className={cn(
                                        'rounded-md px-3 py-1.5 text-sm',
                                        active
                                            ? 'bg-accent font-medium'
                                            : 'text-muted-foreground hover:text-foreground',
                                    )}
                                >
                                    {state.label}
                                </Link>
                            );
                        })}
                    </nav>
                    <AdminFilters filters={filters} placeholder="Team name" />
                </div>
                <AdminTable
                    columns={['Team', 'Plan', 'Status', 'Unpaid bill', '']}
                    minWidth={820}
                >
                    {subscriptions.data.length === 0 ? (
                        <EmptyRow columns={5}>
                            {filters.state || filters.q
                                ? 'No teams match these filters.'
                                : 'No subscriptions yet. Teams appear here after their first checkout.'}
                        </EmptyRow>
                    ) : (
                        subscriptions.data.map((row) => (
                            <Row key={row.team.ulid}>
                                <Cell>
                                    <div className="font-medium">
                                        {row.team.name}
                                    </div>
                                    <div className="text-xs text-muted-foreground">
                                        {row.owner}
                                    </div>
                                </Cell>
                                <Cell>{row.plan}</Cell>
                                <Cell>
                                    {row.status
                                        ? (statusLabels[row.status] ??
                                          row.status)
                                        : 'No subscription'}
                                    {row.endsAt ? (
                                        <div className="text-xs text-muted-foreground">
                                            Ends {formatDate(row.endsAt)}
                                        </div>
                                    ) : null}
                                </Cell>
                                <Cell>
                                    {row.dunning ? (
                                        <>
                                            <div className="text-destructive">
                                                {dunningLabels[
                                                    row.dunning.step
                                                ] ?? row.dunning.step}
                                            </div>
                                            <div className="text-xs text-muted-foreground">
                                                {row.dunning.reason ===
                                                'no_subscription'
                                                    ? 'Managed servers without a subscription'
                                                    : 'Payment failed'}
                                                {row.dunning.since
                                                    ? `, since ${formatDate(row.dunning.since)}`
                                                    : ''}
                                            </div>
                                        </>
                                    ) : (
                                        <span className="text-muted-foreground">
                                            —
                                        </span>
                                    )}
                                </Cell>
                                <Cell>
                                    {row.stripeUrl ? (
                                        <a
                                            href={row.stripeUrl}
                                            target="_blank"
                                            rel="noreferrer"
                                            className="text-sm font-medium hover:underline"
                                        >
                                            Open in Stripe
                                        </a>
                                    ) : null}
                                </Cell>
                            </Row>
                        ))
                    )}
                </AdminTable>
                <Pager meta={subscriptions.meta} />
            </div>
        </>
    );
}

AdminSubscriptions.layout = {
    breadcrumbs: [
        { title: 'Super admin', href: '/admin' },
        { title: 'Subscriptions', href: '/admin/subscriptions' },
    ],
};
