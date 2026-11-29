import { Head, router } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import type { QuotaStatus } from '@/components/upentra/plan-limit-alert';
import { UsageBar } from '@/components/upentra/usage-bar';
import { cn } from '@/lib/utils';

type Limits = {
    servers: number | null;
    apps: number | null;
    deploysPerMonth: number | null;
    members: number | null;
    databases: number | null;
    domains: number | null;
    backupSchedules: number | null;
    backupRetentionDays: number | null;
    apiTokens: number | null;
    apiRequestsPerMinute: number;
};

type Features = {
    apiAccess: boolean;
    ipAllowlist: boolean;
    hourlyBackups: boolean;
};

type QuotaKey =
    | 'servers'
    | 'apps'
    | 'deploys'
    | 'members'
    | 'databases'
    | 'domains'
    | 'backup_schedules'
    | 'api_tokens';

/** Usage bars on the billing page, in order. */
const QUOTA_LABELS: [QuotaKey, string][] = [
    ['servers', 'Servers'],
    ['apps', 'Apps'],
    ['deploys', 'Deploys this month'],
    ['members', 'Members'],
    ['databases', 'Databases'],
    ['domains', 'Custom domains'],
    ['backup_schedules', 'Backup schedules'],
    ['api_tokens', 'API tokens'],
];

type PlanInfo = {
    slug: string;
    name: string;
    priceMonthly: string | null;
    available: boolean;
    limits: Limits;
    features: Features;
    prioritySupport: boolean;
};

type Usage = {
    managed: string;
    servers: number;
    apps: number;
    deploys: number;
    members: number;
    bandwidthBytes: number;
};

const limitText = (value: number | null, one: string, many: string): string =>
    value === null
        ? `Unlimited ${many}`
        : `${value} ${value === 1 ? one : many}`;

function gigabytes(bytes: number): string {
    return `${(bytes / 1024 ** 3).toFixed(bytes > 10 * 1024 ** 3 ? 0 : 1)} GB`;
}

export default function TeamBilling({
    team,
    plan,
    plans,
    subscribed,
    pastDue,
    usage,
    quotas,
    can,
}: {
    team: { ulid: string; name: string };
    plan: PlanInfo;
    plans: PlanInfo[];
    subscribed: boolean;
    pastDue: boolean;
    usage: Usage;
    quotas: Record<QuotaKey, QuotaStatus>;
    can: { manageBilling: boolean };
}) {
    const base = `/teams/${team.ulid}/billing`;
    const choose = (slug: string) =>
        router.post(
            subscribed ? `${base}/plan` : `${base}/checkout`,
            { plan: slug },
            { preserveScroll: true },
        );

    return (
        <>
            <Head title="Billing" />
            <div className="flex flex-1 flex-col gap-8 p-6 lg:p-8">
                <div>
                    <h1 className="text-3xl font-semibold tracking-tight">
                        Billing
                    </h1>
                    <p className="mt-1 text-muted-foreground">
                        {team.name} is on the{' '}
                        <span className="font-medium text-foreground">
                            {plan.name}
                        </span>{' '}
                        plan.
                    </p>
                </div>

                {pastDue ? (
                    <div
                        role="alert"
                        className="max-w-3xl rounded-lg border border-halt/40 bg-halt/5 p-4"
                    >
                        <p className="font-medium text-halt">Payment failed</p>
                        <p className="mt-1">
                            We couldn&apos;t collect the latest invoice. Update
                            the card to keep managed servers running.
                        </p>
                        {can.manageBilling ? (
                            <Button
                                className="mt-3"
                                variant="outline"
                                onClick={() =>
                                    (window.location.href = `${base}/portal`)
                                }
                            >
                                Update card
                            </Button>
                        ) : null}
                    </div>
                ) : null}

                <section
                    aria-labelledby="usage"
                    className="flex max-w-3xl flex-col gap-4"
                >
                    <h2 id="usage" className="text-base font-semibold">
                        This month
                    </h2>
                    <div className="grid gap-5 rounded-lg border bg-card p-5 sm:grid-cols-2">
                        {QUOTA_LABELS.map(([key, label]) => (
                            <UsageBar
                                key={key}
                                label={label}
                                used={quotas[key].used}
                                limit={quotas[key].limit}
                            />
                        ))}
                    </div>
                    <dl className="grid gap-4 sm:grid-cols-2">
                        <div className="rounded-lg border bg-card p-4">
                            <dt className="text-sm text-muted-foreground">
                                Managed servers so far
                            </dt>
                            <dd className="mt-1 text-xl font-semibold tabular-nums">
                                ${usage.managed}
                            </dd>
                            <dd className="text-xs text-muted-foreground">
                                Billed hourly, never more than each
                                server&apos;s monthly price.
                            </dd>
                        </div>
                        <div className="rounded-lg border bg-card p-4">
                            <dt className="text-sm text-muted-foreground">
                                Bandwidth
                            </dt>
                            <dd className="mt-1 text-xl font-semibold tabular-nums">
                                {gigabytes(usage.bandwidthBytes)}
                            </dd>
                            <dd className="text-xs text-muted-foreground">
                                Included; shown for your information.
                            </dd>
                        </div>
                    </dl>
                    {can.manageBilling && subscribed ? (
                        <div>
                            <Button
                                variant="outline"
                                onClick={() =>
                                    (window.location.href = `${base}/portal`)
                                }
                            >
                                Manage card and invoices
                            </Button>
                        </div>
                    ) : null}
                </section>

                <section
                    aria-labelledby="plans"
                    className="flex flex-col gap-4"
                >
                    <h2 id="plans" className="text-base font-semibold">
                        Plans
                    </h2>
                    {!subscribed && can.manageBilling ? (
                        <p className="max-w-3xl text-sm text-muted-foreground">
                            Choosing a plan, Free included, adds your card. A
                            card is needed before creating managed servers.
                        </p>
                    ) : null}
                    <ul className="grid max-w-5xl gap-4 md:grid-cols-2 xl:grid-cols-4">
                        {plans.map((p) => {
                            const current = p.slug === plan.slug;

                            return (
                                <li
                                    key={p.slug}
                                    className={cn(
                                        'flex flex-col gap-3 rounded-lg border bg-card p-5',
                                        current && 'border-signal',
                                    )}
                                >
                                    <div>
                                        <h3 className="font-semibold">
                                            {p.name}
                                        </h3>
                                        <p className="text-sm text-muted-foreground">
                                            {p.priceMonthly === null
                                                ? 'Price not set'
                                                : `$${p.priceMonthly} a month`}
                                        </p>
                                    </div>
                                    <ul className="flex flex-1 flex-col gap-1 text-sm">
                                        <li>
                                            {limitText(
                                                p.limits.servers,
                                                'server',
                                                'servers',
                                            )}
                                        </li>
                                        <li>
                                            {limitText(
                                                p.limits.apps,
                                                'app',
                                                'apps',
                                            )}
                                        </li>
                                        <li>
                                            {p.limits.deploysPerMonth === null
                                                ? 'Unlimited deploys'
                                                : `${p.limits.deploysPerMonth} deploys a month`}
                                        </li>
                                        <li>
                                            {limitText(
                                                p.limits.members,
                                                'member',
                                                'members',
                                            )}
                                        </li>
                                        <li>
                                            {limitText(
                                                p.limits.databases,
                                                'database',
                                                'databases',
                                            )}
                                        </li>
                                        <li>
                                            {limitText(
                                                p.limits.domains,
                                                'custom domain',
                                                'custom domains',
                                            )}
                                        </li>
                                        <li>
                                            {limitText(
                                                p.limits.backupSchedules,
                                                'backup schedule',
                                                'backup schedules',
                                            )}
                                            {p.limits.backupRetentionDays ===
                                            null
                                                ? ''
                                                : `, kept up to ${p.limits.backupRetentionDays} days`}
                                            {p.features.hourlyBackups
                                                ? ', hourly'
                                                : ''}
                                        </li>
                                        <li>
                                            {p.features.apiAccess
                                                ? `API: ${limitText(p.limits.apiTokens, 'token', 'tokens').toLowerCase()}, ${p.limits.apiRequestsPerMinute} requests a minute`
                                                : 'No API access'}
                                        </li>
                                        {p.features.ipAllowlist ? (
                                            <li>IP allowlist</li>
                                        ) : null}
                                        <li>
                                            Marketplace apps
                                            {p.prioritySupport
                                                ? ' and priority support'
                                                : ''}
                                        </li>
                                    </ul>
                                    {current && subscribed ? (
                                        <p className="text-sm font-medium text-signal">
                                            Your plan
                                        </p>
                                    ) : can.manageBilling ? (
                                        <Button
                                            variant={
                                                current ? 'default' : 'outline'
                                            }
                                            disabled={!p.available}
                                            onClick={() => choose(p.slug)}
                                        >
                                            {!p.available
                                                ? 'Not available yet'
                                                : subscribed
                                                  ? `Switch to ${p.name}`
                                                  : `Choose ${p.name}`}
                                        </Button>
                                    ) : null}
                                </li>
                            );
                        })}
                    </ul>
                    {!can.manageBilling ? (
                        <p className="text-sm text-muted-foreground">
                            Only team owners can change the plan.
                        </p>
                    ) : null}
                </section>
            </div>
        </>
    );
}
