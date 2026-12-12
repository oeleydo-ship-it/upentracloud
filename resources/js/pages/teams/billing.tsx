import { Head, Link, router } from "@inertiajs/react";
import {
    AlertTriangle,
    Check,
    CreditCard,
    Gauge,
    Minus,
    Network,
    Receipt,
    Server as ServerIcon,
    Sparkles,
    Zap,
} from "lucide-react";
import { useState } from "react";
import type { ReactNode } from "react";
import { Button } from "@/components/ui/button";
import type { QuotaStatus } from "@/components/upentra/plan-limit-alert";
import { TeamSettingsTabs } from "@/components/upentra/team-settings-tabs";
import { UsageBar } from "@/components/upentra/usage-bar";
import { cn } from "@/lib/utils";
import type { TrialStatus } from "@/types/teams";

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
    | "servers"
    | "apps"
    | "deploys"
    | "members"
    | "databases"
    | "domains"
    | "backup_schedules"
    | "api_tokens";

/** Usage bars on the billing page, in order. */
const QUOTA_LABELS: [QuotaKey, string][] = [
    ["servers", "Own & connected servers"],
    ["apps", "Apps"],
    ["deploys", "Deploys this month"],
    ["members", "Members"],
    ["databases", "Databases"],
    ["domains", "Custom domains"],
    ["backup_schedules", "Backup schedules"],
    ["api_tokens", "API tokens"],
];

type PlanInfo = {
    slug: string;
    name: string;
    priceMonthly: string | null;
    priceYearly: string | null;
    priceLifetime: string | null;
    available: boolean;
    availableYearly: boolean;
    availableLifetime: boolean;
    trialDays: number;
    /** Whether choosing this plan now starts a free trial. */
    trialOffered: boolean;
    /** The trial starts in Stripe Checkout (card first), or at once without a card. */
    trialRequiresCard: boolean;
    limits: Limits;
    features: Features;
    prioritySupport: boolean;
};

/** A managed server bought on its own monthly subscription. */
type ManagedServerRow = {
    ulid: string;
    name: string;
    plan: string | null;
    priceMonthly: string | null;
    status: "active" | "awaiting_payment" | "past_due" | "ended";
};

const MANAGED_STATUS: Record<
    ManagedServerRow["status"],
    { text: string; className: string }
> = {
    active: {
        text: "Active",
        className: "bg-emerald-500/10 text-emerald-700 dark:text-emerald-400",
    },
    awaiting_payment: {
        text: "Awaiting payment",
        className: "bg-amber-500/10 text-amber-700 dark:text-amber-400",
    },
    past_due: { text: "Payment failed", className: "bg-halt/10 text-halt" },
    ended: { text: "Ended", className: "bg-muted text-muted-foreground" },
};

type Usage = {
    managed: string;
    servers: number;
    apps: number;
    deploys: number;
    members: number;
    bandwidthBytes: number;
    /** Build boost this month: dollars after free minutes, minutes used, free minutes left. */
    boost: string;
    boostMinutes: number;
    boostFreeLeft: number;
};

/** How a plan is paid for: every month, every year, or once for good. */
type Interval = "month" | "year" | "lifetime";

const PERIOD_LABELS: Record<Interval, string> = {
    month: "Monthly",
    year: "Yearly",
    lifetime: "Lifetime",
};

function priceFor(p: PlanInfo, interval: Interval): string | null {
    return interval === "year"
        ? p.priceYearly
        : interval === "lifetime"
          ? p.priceLifetime
          : p.priceMonthly;
}

function availableFor(p: PlanInfo, interval: Interval): boolean {
    return interval === "year"
        ? p.availableYearly
        : interval === "lifetime"
          ? p.availableLifetime
          : p.available;
}

/** "/ month", "/ year", or "once" after a price. */
function priceSuffix(interval: Interval): string {
    return interval === "lifetime" ? "once" : `/ ${interval}`;
}

/** "Save 17%" when a year costs less than twelve months. */
function yearlySaving(p: PlanInfo): string | null {
    const monthly = Number(p.priceMonthly);
    const yearly = Number(p.priceYearly);
    if (!p.priceMonthly || !p.priceYearly || monthly <= 0) {
        return null;
    }
    const percent = Math.round((1 - yearly / (monthly * 12)) * 100);

    return percent > 0 ? `Save ${percent}%` : null;
}

function longDate(iso: string): string {
    return new Date(iso).toLocaleDateString(undefined, {
        year: "numeric",
        month: "long",
        day: "numeric",
    });
}

const limitText = (value: number | null, one: string, many: string): string =>
    value === null
        ? `Unlimited ${many}`
        : `${value} ${value === 1 ? one : many}`;

function gigabytes(bytes: number): string {
    return `${(bytes / 1024 ** 3).toFixed(bytes > 10 * 1024 ** 3 ? 0 : 1)} GB`;
}

/** What a plan includes, as lines for its card. */
function planLines(p: PlanInfo): { text: string; included: boolean }[] {
    return [
        {
            text: limitText(
                p.limits.servers,
                "own or connected server",
                "own or connected servers",
            ),
            included: true,
        },
        { text: limitText(p.limits.apps, "app", "apps"), included: true },
        {
            text:
                p.limits.deploysPerMonth === null
                    ? "Unlimited deploys"
                    : `${p.limits.deploysPerMonth} deploys a month`,
            included: true,
        },
        {
            text: limitText(p.limits.members, "member", "members"),
            included: true,
        },
        {
            text: limitText(p.limits.databases, "database", "databases"),
            included: true,
        },
        {
            text: limitText(
                p.limits.domains,
                "custom domain",
                "custom domains",
            ),
            included: true,
        },
        {
            text:
                limitText(
                    p.limits.backupSchedules,
                    "backup schedule",
                    "backup schedules",
                ) +
                (p.limits.backupRetentionDays === null
                    ? ""
                    : `, kept up to ${p.limits.backupRetentionDays} days`) +
                (p.features.hourlyBackups ? ", hourly" : ""),
            included: true,
        },
        {
            text: p.features.apiAccess
                ? `API: ${limitText(p.limits.apiTokens, "token", "tokens").toLowerCase()}, ${p.limits.apiRequestsPerMinute} requests a minute`
                : "No API access",
            included: p.features.apiAccess,
        },
        { text: "IP allowlist", included: p.features.ipAllowlist },
        { text: "Marketplace apps", included: true },
        { text: "Priority support", included: p.prioritySupport },
    ];
}

function StatCard({
    icon,
    label,
    value,
    hint,
}: {
    icon: ReactNode;
    label: string;
    value: ReactNode;
    hint: string;
}) {
    return (
        <div className="flex flex-col gap-3 rounded-xl border bg-card p-5">
            <div className="flex items-center gap-2 text-sm text-muted-foreground">
                <span className="flex size-8 items-center justify-center rounded-lg bg-muted text-foreground">
                    {icon}
                </span>
                {label}
            </div>
            <div className="text-2xl font-semibold tracking-tight tabular-nums">
                {value}
            </div>
            <p className="text-xs text-muted-foreground">{hint}</p>
        </div>
    );
}

export default function TeamBilling({
    team,
    plan,
    plans,
    subscribed,
    interval: paidBy,
    trial,
    lifetimePurchasedAt,
    pastDue,
    usage,
    quotas,
    managedServers = [],
    can,
}: {
    team: { ulid: string; name: string };
    plan: PlanInfo;
    plans: PlanInfo[];
    subscribed: boolean;
    /** How the plan is paid: month or year (subscription), lifetime (bought once), trial (no card yet), or null on Free. */
    interval: Interval | "trial" | null;
    /** A running free trial, with or without a card. */
    trial: TrialStatus | null;
    lifetimePurchasedAt: string | null;
    pastDue: boolean;
    usage: Usage;
    quotas: Record<QuotaKey, QuotaStatus>;
    managedServers?: ManagedServerRow[];
    can: { manageBilling: boolean };
}) {
    // A trial without a card isn't paid for yet: shown like Free, with the trial on top.
    const interval = paidBy === "trial" ? null : paidBy;
    const onLocalTrial = trial?.kind === "no_card";
    const managedMonthly = managedServers
        .filter((m) => m.status === "active" || m.status === "past_due")
        .reduce((sum, m) => sum + Number(m.priceMonthly ?? 0), 0);
    const hourlySoFar = Number(usage.managed);
    const base = `/teams/${team.ulid}/billing`;
    const periods: Interval[] = [
        "month",
        ...(plans.some((p) => p.availableYearly) ? (["year"] as const) : []),
        ...(plans.some((p) => p.availableLifetime)
            ? (["lifetime"] as const)
            : []),
    ];
    const [period, setPeriod] = useState<Interval>(
        interval !== null && periods.includes(interval) ? interval : "month",
    );
    // A trial without a card starts at once; everything else goes to Stripe.
    const startsTrialHere = (p: PlanInfo) =>
        !subscribed &&
        period !== "lifetime" &&
        p.trialOffered &&
        !p.trialRequiresCard;
    const choose = (p: PlanInfo, to: Interval = period) =>
        router.post(
            to === "lifetime"
                ? `${base}/lifetime`
                : subscribed
                  ? `${base}/plan`
                  : startsTrialHere(p)
                    ? `${base}/trial`
                    : `${base}/checkout`,
            { plan: p.slug, interval: to },
            { preserveScroll: true },
        );
    const currentPrice = priceFor(plan, interval ?? "month");
    // Plans are sorted lowest first; a lifetime plan includes every plan up to it.
    const ownedForLife =
        interval === "lifetime"
            ? plans.findIndex((p) => p.slug === plan.slug)
            : -1;
    const openPortal = () => (window.location.href = `${base}/portal`);

    const status = pastDue
        ? { text: "Payment failed", className: "bg-halt/10 text-halt" }
        : interval === "lifetime"
          ? { text: "Lifetime", className: "bg-primary/10 text-primary" }
          : trial
            ? { text: "Free trial", className: "bg-primary/10 text-primary" }
            : subscribed
              ? {
                    text: "Active",
                    className:
                        "bg-emerald-500/10 text-emerald-700 dark:text-emerald-400",
                }
              : {
                    text: "No subscription",
                    className: "bg-muted text-muted-foreground",
                };

    return (
        <>
            <Head title="Billing" />
            <div className="mx-auto flex w-full max-w-6xl flex-1 flex-col gap-8 p-6 lg:p-8">
                <TeamSettingsTabs
                    team={team}
                    active="billing"
                    actions={
                        can.manageBilling && subscribed ? (
                            <Button variant="outline" onClick={openPortal}>
                                <CreditCard className="size-4" />
                                Manage card and invoices
                            </Button>
                        ) : null
                    }
                />

                {pastDue ? (
                    <div
                        role="alert"
                        className="flex flex-wrap items-start gap-3 rounded-xl border border-halt/40 bg-halt/5 p-4"
                    >
                        <AlertTriangle className="mt-0.5 size-5 shrink-0 text-halt" />
                        <div className="min-w-0 flex-1">
                            <p className="font-medium text-halt">
                                Payment failed
                            </p>
                            <p className="mt-0.5 text-sm">
                                We couldn&apos;t collect the latest invoice.
                                Update the card to keep managed servers running.
                            </p>
                        </div>
                        {can.manageBilling ? (
                            <Button variant="outline" onClick={openPortal}>
                                Update card
                            </Button>
                        ) : null}
                    </div>
                ) : null}

                {/* Overview */}
                <section
                    aria-label="Overview"
                    className="grid gap-4 lg:grid-cols-3"
                >
                    <div className="relative flex flex-col gap-3 overflow-hidden rounded-xl border bg-card p-5">
                        <div
                            aria-hidden="true"
                            className="absolute inset-x-0 top-0 h-1 bg-primary"
                        />
                        <div className="flex items-center justify-between gap-2">
                            <span className="flex items-center gap-2 text-sm text-muted-foreground">
                                <span className="flex size-8 items-center justify-center rounded-lg bg-primary/10 text-primary">
                                    <Sparkles className="size-4" />
                                </span>
                                Current plan
                            </span>
                            <span
                                className={cn(
                                    "rounded-full px-2 py-0.5 text-xs font-medium",
                                    status.className,
                                )}
                            >
                                {status.text}
                            </span>
                        </div>
                        <div className="flex items-baseline gap-2">
                            <span className="text-2xl font-semibold tracking-tight">
                                {plan.name}
                            </span>
                            <span className="text-sm text-muted-foreground">
                                {onLocalTrial
                                    ? "Free during the trial"
                                    : currentPrice === null
                                      ? "Price not set"
                                      : interval === "lifetime"
                                        ? `$${currentPrice} paid once`
                                        : `$${currentPrice} / ${interval ?? "month"}`}
                            </span>
                        </div>
                        {lifetimePurchasedAt ? (
                            <p className="text-sm">
                                Yours for good since{" "}
                                <span className="font-medium">
                                    {longDate(lifetimePurchasedAt)}
                                </span>
                                . Managed servers are billed separately, each on
                                its own.
                            </p>
                        ) : null}
                        {trial ? (
                            <div className="flex flex-col gap-2 rounded-lg bg-primary/5 p-3 text-sm">
                                <p>
                                    Trial ends on{" "}
                                    <span className="font-medium">
                                        {longDate(trial.endsAt)}
                                    </span>{" "}
                                    ({trial.daysLeft}{" "}
                                    {trial.daysLeft === 1 ? "day" : "days"}{" "}
                                    left).{" "}
                                    {trial.kind === "card"
                                        ? "Your card is charged then unless you cancel."
                                        : `Add a card to keep ${plan.name}; nothing is charged before the trial ends. Without one, the team moves to Free: nothing is deleted, but items beyond Free's limits can't be added to.`}
                                </p>
                                {onLocalTrial && can.manageBilling ? (
                                    <Button
                                        size="sm"
                                        className="w-fit"
                                        disabled={!plan.available}
                                        onClick={() => choose(plan, "month")}
                                    >
                                        <CreditCard className="size-4" />
                                        Add a card
                                    </Button>
                                ) : null}
                            </div>
                        ) : null}
                        <a
                            href="#plans"
                            className="text-xs font-medium text-primary hover:underline"
                        >
                            Compare plans
                        </a>
                    </div>
                    <StatCard
                        icon={<Receipt className="size-4" />}
                        label="Managed servers"
                        value={`$${managedMonthly.toFixed(2)} / month`}
                        hint={
                            hourlySoFar > 0
                                ? `Billed monthly per server, apart from your plan. Older servers billed hourly: $${usage.managed} so far this month.`
                                : "Billed monthly per server, apart from your plan."
                        }
                    />
                    <StatCard
                        icon={<Network className="size-4" />}
                        label="Bandwidth"
                        value={gigabytes(usage.bandwidthBytes)}
                        hint="Included; shown for your information."
                    />
                    {usage.boostMinutes > 0 || usage.boostFreeLeft > 0 ? (
                        <StatCard
                            icon={<Zap className="size-4" />}
                            label="Build boost"
                            value={`$${usage.boost}`}
                            hint={`${usage.boostMinutes} min this month${usage.boostFreeLeft > 0 ? `, ${usage.boostFreeLeft} free min left` : ""}. Billed by the minute with managed servers.`}
                        />
                    ) : null}
                </section>

                {/* Managed servers, each its own monthly subscription */}
                <section
                    aria-labelledby="managed-servers"
                    className="flex flex-col gap-4"
                >
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <div className="flex items-center gap-2">
                            <ServerIcon className="size-4 text-muted-foreground" />
                            <h2
                                id="managed-servers"
                                className="text-base font-semibold"
                            >
                                Managed servers
                            </h2>
                        </div>
                        <Link
                            href="/servers/create?mode=managed"
                            className="text-xs font-medium text-primary hover:underline"
                        >
                            Add a managed server
                        </Link>
                    </div>
                    {managedServers.length === 0 ? (
                        <p className="rounded-xl border border-dashed bg-card p-5 text-sm text-muted-foreground">
                            No managed servers yet. Each one is a monthly
                            subscription of its own, on any plan, Free included.
                            Deleting a server ends its billing and credits the
                            unused days.
                        </p>
                    ) : (
                        <div className="overflow-hidden rounded-xl border bg-card">
                            <table className="w-full text-sm">
                                <thead className="border-b bg-muted/40 text-left text-xs text-muted-foreground">
                                    <tr>
                                        <th className="px-4 py-2 font-medium">
                                            Server
                                        </th>
                                        <th className="px-4 py-2 font-medium">
                                            Plan
                                        </th>
                                        <th className="px-4 py-2 font-medium">
                                            Status
                                        </th>
                                        <th className="px-4 py-2 text-right font-medium">
                                            Price
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {managedServers.map((m) => (
                                        <tr key={m.ulid}>
                                            <td className="px-4 py-2.5">
                                                <Link
                                                    href={`/servers/${m.ulid}`}
                                                    className="font-medium hover:underline"
                                                >
                                                    {m.name}
                                                </Link>
                                            </td>
                                            <td className="px-4 py-2.5 text-muted-foreground">
                                                {m.plan ?? "—"}
                                            </td>
                                            <td className="px-4 py-2.5">
                                                <span
                                                    className={cn(
                                                        "rounded-full px-2 py-0.5 text-xs font-medium",
                                                        MANAGED_STATUS[m.status]
                                                            .className,
                                                    )}
                                                >
                                                    {
                                                        MANAGED_STATUS[m.status]
                                                            .text
                                                    }
                                                </span>
                                            </td>
                                            <td className="px-4 py-2.5 text-right tabular-nums">
                                                {m.priceMonthly
                                                    ? `$${m.priceMonthly} / month`
                                                    : "—"}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>

                {/* Usage */}
                <section
                    aria-labelledby="usage"
                    className="flex flex-col gap-4"
                >
                    <div className="flex items-center gap-2">
                        <Gauge className="size-4 text-muted-foreground" />
                        <h2 id="usage" className="text-base font-semibold">
                            Usage this month
                        </h2>
                    </div>
                    <div className="grid gap-px overflow-hidden rounded-xl border bg-border sm:grid-cols-2 lg:grid-cols-4">
                        {QUOTA_LABELS.map(([key, label]) => (
                            <div key={key} className="bg-card p-5">
                                <UsageBar
                                    label={label}
                                    used={quotas[key].used}
                                    limit={quotas[key].limit}
                                />
                            </div>
                        ))}
                    </div>
                </section>

                {/* Plans */}
                <section
                    id="plans"
                    aria-labelledby="plans-heading"
                    className="flex scroll-mt-6 flex-col gap-4"
                >
                    <div>
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <h2
                                id="plans-heading"
                                className="text-base font-semibold"
                            >
                                Plans
                            </h2>
                            {periods.length > 1 ? (
                                <div
                                    role="radiogroup"
                                    aria-label="Billing period"
                                    className="inline-flex rounded-lg border bg-muted p-0.5 text-sm"
                                >
                                    {periods.map((value) => (
                                        <button
                                            key={value}
                                            type="button"
                                            role="radio"
                                            aria-checked={period === value}
                                            onClick={() => setPeriod(value)}
                                            className={cn(
                                                "rounded-md px-3 py-1 font-medium text-muted-foreground transition-colors",
                                                period === value &&
                                                    "bg-background text-foreground shadow-sm",
                                            )}
                                        >
                                            {PERIOD_LABELS[value]}
                                        </button>
                                    ))}
                                </div>
                            ) : null}
                        </div>
                        {!subscribed && can.manageBilling ? (
                            <p className="mt-1 text-sm text-muted-foreground">
                                Plans cover your own-provider and connected
                                servers and the rest of the platform. Managed
                                servers aren&apos;t part of a plan: each is paid
                                for monthly when you create it, on any plan,
                                Free included. During a free trial nothing is
                                charged until the trial ends. A lifetime plan is
                                paid once.
                            </p>
                        ) : null}
                    </div>
                    <ul className="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
                        {plans.map((p) => {
                            const current = p.slug === plan.slug;
                            const yours =
                                current &&
                                interval === period &&
                                (subscribed || period === "lifetime");
                            const includedForLife =
                                !yours && plans.indexOf(p) <= ownedForLife;
                            const price = priceFor(p, period);
                            const available = availableFor(p, period);
                            const saving =
                                period === "year" ? yearlySaving(p) : null;

                            return (
                                <li
                                    key={p.slug}
                                    className={cn(
                                        "relative flex flex-col gap-5 rounded-xl border bg-card p-5",
                                        current &&
                                            "border-primary ring-1 ring-primary",
                                    )}
                                >
                                    <div className="flex items-start justify-between gap-2">
                                        <h3 className="font-semibold">
                                            {p.name}
                                        </h3>
                                        {current ? (
                                            <span className="rounded-full bg-primary px-2 py-0.5 text-[11px] font-semibold text-primary-foreground">
                                                Current
                                            </span>
                                        ) : null}
                                    </div>
                                    <div className="-mt-3 flex flex-col gap-1.5">
                                        {price === null ? (
                                            <span className="text-sm text-muted-foreground">
                                                Price not set
                                            </span>
                                        ) : (
                                            <span className="flex flex-wrap items-baseline gap-1">
                                                <span className="text-3xl font-semibold tracking-tight tabular-nums">
                                                    ${price}
                                                </span>
                                                <span className="text-sm text-muted-foreground">
                                                    {priceSuffix(period)}
                                                </span>
                                                {saving ? (
                                                    <span className="ml-1 rounded-full bg-emerald-500/10 px-2 py-0.5 text-[11px] font-medium text-emerald-700 dark:text-emerald-400">
                                                        {saving}
                                                    </span>
                                                ) : null}
                                            </span>
                                        )}
                                        {p.trialOffered &&
                                        !subscribed &&
                                        period !== "lifetime" ? (
                                            <span className="w-fit rounded-full bg-primary/10 px-2 py-0.5 text-xs font-medium text-primary">
                                                {p.trialDays}-day free trial
                                                {p.trialRequiresCard
                                                    ? " · card required"
                                                    : " · no card needed"}
                                            </span>
                                        ) : null}
                                    </div>
                                    <ul className="flex flex-1 flex-col gap-2 border-t pt-4 text-sm">
                                        {planLines(p).map((line) => (
                                            <li
                                                key={line.text}
                                                className={cn(
                                                    "flex gap-2",
                                                    !line.included &&
                                                        "text-muted-foreground",
                                                )}
                                            >
                                                {line.included ? (
                                                    <Check className="mt-0.5 size-4 shrink-0 text-primary" />
                                                ) : (
                                                    <Minus className="mt-0.5 size-4 shrink-0" />
                                                )}
                                                <span>{line.text}</span>
                                            </li>
                                        ))}
                                    </ul>
                                    {yours ? (
                                        <Button variant="secondary" disabled>
                                            {period === "lifetime"
                                                ? "Yours for life"
                                                : "Your plan"}
                                        </Button>
                                    ) : includedForLife ? (
                                        <Button variant="secondary" disabled>
                                            Included in your lifetime plan
                                        </Button>
                                    ) : can.manageBilling ? (
                                        <Button
                                            variant={
                                                current ? "default" : "outline"
                                            }
                                            disabled={!available}
                                            onClick={() => choose(p)}
                                        >
                                            {!available
                                                ? period !== "month" &&
                                                  p.available
                                                    ? `Not available ${period === "year" ? "yearly" : "for life"} yet`
                                                    : "Not available yet"
                                                : period === "lifetime"
                                                  ? `Buy ${p.name} for life`
                                                  : current &&
                                                      subscribed &&
                                                      interval !== "lifetime"
                                                    ? `Switch to ${period === "year" ? "yearly" : "monthly"}`
                                                    : subscribed
                                                      ? `Switch to ${p.name}`
                                                      : current && onLocalTrial
                                                        ? `Add a card to keep ${p.name}`
                                                        : p.trialOffered
                                                          ? `Start ${p.trialDays}-day free trial`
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
