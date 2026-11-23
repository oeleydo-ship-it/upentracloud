import { Head } from '@inertiajs/react';

type Revenue = {
    subscriptions: string;
    managed: string;
    providerCost: string;
    margin: string;
    activeSubscriptions: number;
    managedServers: number;
};

export default function AdminRevenue({
    month,
    revenue,
}: {
    month: string;
    revenue: Revenue;
}) {
    const rows: { label: string; value: string; note: string }[] = [
        {
            label: 'Subscriptions',
            value: `$${revenue.subscriptions}`,
            note: `${revenue.activeSubscriptions} active, at list price`,
        },
        {
            label: 'Managed servers',
            value: `$${revenue.managed}`,
            note: `${revenue.managedServers} servers billed this month`,
        },
        {
            label: 'Provider cost',
            value: `$${revenue.providerCost}`,
            note: 'Hours run × provider hourly cost, capped monthly',
        },
        {
            label: 'Gross margin on servers',
            value: `$${revenue.margin}`,
            note: 'Managed servers minus provider cost',
        },
    ];

    return (
        <>
            <Head title="Revenue" />
            <div className="flex flex-1 flex-col gap-6 p-6 lg:p-8">
                <div>
                    <h1 className="text-3xl font-semibold tracking-tight">
                        Revenue
                    </h1>
                    <p className="mt-1 max-w-prose text-muted-foreground">
                        {month}, estimated from Upentra&apos;s records. Stripe
                        invoices are the source of truth for discounts, taxes
                        and refunds.
                    </p>
                </div>
                <dl className="grid max-w-4xl gap-4 sm:grid-cols-2">
                    {rows.map((row) => (
                        <div
                            key={row.label}
                            className="rounded-lg border bg-card p-5"
                        >
                            <dt className="text-sm text-muted-foreground">
                                {row.label}
                            </dt>
                            <dd className="mt-1 text-2xl font-semibold tabular-nums">
                                {row.value}
                            </dd>
                            <dd className="mt-1 text-xs text-muted-foreground">
                                {row.note}
                            </dd>
                        </div>
                    ))}
                </dl>
            </div>
        </>
    );
}
