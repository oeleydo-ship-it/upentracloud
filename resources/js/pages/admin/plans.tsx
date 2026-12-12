import { Head, useForm } from "@inertiajs/react";
import { Check, Minus, Pencil } from "lucide-react";
import type { FormEvent, ReactNode } from "react";
import { useState } from "react";
import InputError from "@/components/input-error";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from "@/components/ui/select";
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetFooter,
    SheetHeader,
    SheetTitle,
} from "@/components/ui/sheet";
import { ManagedPlansAdmin } from "@/components/upentra/managed-plans-admin";
import type {
    ManagedPlan,
    ManagedSize,
} from "@/components/upentra/managed-plans-admin";
import { cn } from "@/lib/utils";

type AdminPlan = {
    ulid: string;
    slug: string;
    name: string;
    maxServers: number | null;
    maxApps: number | null;
    maxDeploysPerMonth: number | null;
    maxMembers: number | null;
    maxDatabases: number | null;
    maxDomains: number | null;
    maxBackupSchedules: number | null;
    maxBackupRetentionDays: number | null;
    maxApiTokens: number | null;
    apiRequestsPerMinute: number;
    apiAccess: boolean;
    ipAllowlist: boolean;
    hourlyBackups: boolean;
    prioritySupport: boolean;
    buildBoost: boolean;
    buildBoostFreeMinutes: number;
    priceMonthly: string | null;
    stripePriceId: string | null;
    priceYearly: string | null;
    yearlyStripePriceId: string | null;
    priceLifetime: string | null;
    lifetimeStripePriceId: string | null;
    trialDays: number;
    /** null: follows the platform default. */
    trialRequiresCard: boolean | null;
    trialRequiresCardEffective: boolean;
    isActive: boolean;
    available: boolean;
    availableYearly: boolean;
    availableLifetime: boolean;
    teams: number;
};

type LimitKey =
    | "max_servers"
    | "max_apps"
    | "max_deploys_per_month"
    | "max_members"
    | "max_databases"
    | "max_domains"
    | "max_backup_schedules"
    | "max_backup_retention_days"
    | "max_api_tokens";

type FeatureKey =
    | "api_access"
    | "ip_allowlist"
    | "hourly_backups"
    | "priority_support"
    | "build_boost"
    | "is_active";

const money = (value: string | null): string | null =>
    value === null || value === "" ? null : `$${Number(value).toFixed(2)}`;

/** Where the plan is on sale, as one short badge. */
function saleBadge(plan: AdminPlan): { label: string; tone: string } {
    if (!plan.isActive) {
        return {
            label: "Hidden",
            tone: "border-border text-muted-foreground",
        };
    }
    const terms = [
        plan.available ? "monthly" : null,
        plan.availableYearly ? "yearly" : null,
        plan.availableLifetime ? "lifetime" : null,
    ].filter(Boolean);

    if (terms.length === 0) {
        return plan.slug === "free"
            ? { label: "Default", tone: "border-border text-foreground" }
            : {
                  label: "No Stripe price",
                  tone: "border-caution/50 bg-caution/10 text-caution",
              };
    }

    return {
        label: `On sale ${terms.join(", ")}`,
        tone: "border-live/40 bg-live/10 text-live",
    };
}

function Limit({ value, unit }: { value: number | null; unit?: string }) {
    if (value === null) {
        return <span className="text-muted-foreground">Unlimited</span>;
    }

    return (
        <span className="tabular-nums">
            {value.toLocaleString()}
            {unit ? (
                <span className="text-muted-foreground"> {unit}</span>
            ) : null}
        </span>
    );
}

function Included({ on }: { on: boolean }) {
    return on ? (
        <Check className="size-4 text-live" aria-label="Included" />
    ) : (
        <Minus
            className="size-4 text-muted-foreground/60"
            aria-label="Not included"
        />
    );
}

type Row = { label: string; hint?: string; cell: (p: AdminPlan) => ReactNode };

const GROUPS: { title: string; rows: Row[] }[] = [
    {
        title: "Pricing",
        rows: [
            {
                label: "Monthly",
                cell: (p) =>
                    money(p.priceMonthly) ?? (p.slug === "free" ? "$0" : "—"),
            },
            {
                label: "Yearly",
                cell: (p) => money(p.priceYearly) ?? "—",
            },
            {
                label: "Lifetime",
                cell: (p) => money(p.priceLifetime) ?? "—",
            },
            {
                label: "Free trial",
                cell: (p) =>
                    p.trialDays > 0
                        ? `${p.trialDays} days · ${p.trialRequiresCardEffective ? "card first" : "no card"}`
                        : "—",
            },
        ],
    },
    {
        title: "Resources",
        rows: [
            {
                label: "Own & connected servers",
                hint: "Managed servers are billed one by one",
                cell: (p) => <Limit value={p.maxServers} />,
            },
            { label: "Apps", cell: (p) => <Limit value={p.maxApps} /> },
            { label: "Members", cell: (p) => <Limit value={p.maxMembers} /> },
            {
                label: "Databases",
                cell: (p) => <Limit value={p.maxDatabases} />,
            },
            {
                label: "Custom domains",
                cell: (p) => <Limit value={p.maxDomains} />,
            },
        ],
    },
    {
        title: "Each month",
        rows: [
            {
                label: "Deploys",
                cell: (p) => <Limit value={p.maxDeploysPerMonth} />,
            },
        ],
    },
    {
        title: "Backups",
        rows: [
            {
                label: "Backup schedules",
                cell: (p) => <Limit value={p.maxBackupSchedules} />,
            },
            {
                label: "Retention",
                cell: (p) => (
                    <Limit value={p.maxBackupRetentionDays} unit="days" />
                ),
            },
            {
                label: "Hourly backups",
                cell: (p) => <Included on={p.hourlyBackups} />,
            },
        ],
    },
    {
        title: "API",
        rows: [
            {
                label: "API access",
                cell: (p) => <Included on={p.apiAccess} />,
            },
            {
                label: "API tokens",
                cell: (p) =>
                    p.apiAccess ? <Limit value={p.maxApiTokens} /> : "—",
            },
            {
                label: "Requests a minute",
                hint: "Per token",
                cell: (p) => <Limit value={p.apiRequestsPerMinute} />,
            },
        ],
    },
    {
        title: "Features",
        rows: [
            {
                label: "IP allowlist",
                cell: (p) => <Included on={p.ipAllowlist} />,
            },
            {
                label: "Priority support",
                cell: (p) => <Included on={p.prioritySupport} />,
            },
            {
                label: "Build boost",
                cell: (p) => <Included on={p.buildBoost} />,
            },
            {
                label: "Free boost minutes",
                hint: "Each month",
                cell: (p) =>
                    p.buildBoost ? (
                        <Limit value={p.buildBoostFreeMinutes} />
                    ) : (
                        "—"
                    ),
            },
        ],
    },
];

function PlanTable({
    plans,
    onEdit,
}: {
    plans: AdminPlan[];
    onEdit: (plan: AdminPlan) => void;
}) {
    return (
        <div className="overflow-x-auto rounded-lg border bg-card">
            <table className="w-full min-w-[46rem] text-sm">
                <thead>
                    <tr className="border-b align-top">
                        <th className="w-56 p-4 text-left text-xs font-medium text-muted-foreground">
                            Plan
                        </th>
                        {plans.map((plan) => {
                            const badge = saleBadge(plan);

                            return (
                                <th
                                    key={plan.ulid}
                                    scope="col"
                                    className="p-4 text-left font-normal"
                                >
                                    <div className="flex flex-col items-start gap-1.5">
                                        <span className="text-base font-semibold">
                                            {plan.name}
                                        </span>
                                        <Badge
                                            variant="outline"
                                            className={cn(
                                                "font-normal",
                                                badge.tone,
                                            )}
                                        >
                                            {badge.label}
                                        </Badge>
                                        <span className="text-xs text-muted-foreground">
                                            {plan.teams === 1
                                                ? "1 team"
                                                : `${plan.teams.toLocaleString()} teams`}
                                        </span>
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            className="mt-1 h-7"
                                            onClick={() => onEdit(plan)}
                                        >
                                            <Pencil className="size-3.5" />
                                            Edit {plan.name}
                                        </Button>
                                    </div>
                                </th>
                            );
                        })}
                    </tr>
                </thead>
                {GROUPS.map((group) => (
                    <tbody key={group.title} className="border-b last:border-0">
                        <tr>
                            <th
                                colSpan={plans.length + 1}
                                scope="colgroup"
                                className="bg-muted/40 px-4 py-2 text-left text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                            >
                                {group.title}
                            </th>
                        </tr>
                        {group.rows.map((row) => (
                            <tr
                                key={row.label}
                                className="border-t border-border/50 first:border-0"
                            >
                                <th
                                    scope="row"
                                    className="px-4 py-2 text-left font-normal"
                                >
                                    {row.label}
                                    {row.hint ? (
                                        <span className="block text-xs text-muted-foreground">
                                            {row.hint}
                                        </span>
                                    ) : null}
                                </th>
                                {plans.map((plan) => (
                                    <td key={plan.ulid} className="px-4 py-2">
                                        {row.cell(plan)}
                                    </td>
                                ))}
                            </tr>
                        ))}
                    </tbody>
                ))}
            </table>
        </div>
    );
}

function Toggle({
    id,
    checked,
    onChange,
    label,
}: {
    id: string;
    checked: boolean;
    onChange: (on: boolean) => void;
    label: string;
}) {
    return (
        <button
            id={id}
            type="button"
            role="switch"
            aria-checked={checked}
            aria-label={label}
            onClick={() => onChange(!checked)}
            className={cn(
                "relative inline-flex h-5 w-9 shrink-0 items-center rounded-full border transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none",
                checked ? "border-signal bg-signal" : "border-border bg-muted",
            )}
        >
            <span
                className={cn(
                    "inline-block size-4 rounded-full bg-background shadow transition-transform",
                    checked ? "translate-x-4" : "translate-x-0.5",
                )}
            />
        </button>
    );
}

function Section({
    title,
    description,
    children,
}: {
    title: string;
    description?: string;
    children: ReactNode;
}) {
    return (
        <section className="flex flex-col gap-3 border-t pt-5 first:border-0 first:pt-0">
            <div>
                <h3 className="text-sm font-semibold">{title}</h3>
                {description ? (
                    <p className="text-xs text-muted-foreground">
                        {description}
                    </p>
                ) : null}
            </div>
            {children}
        </section>
    );
}

const toLimit = (value: string): number | null =>
    value.trim() === "" ? null : Number(value);
const orNull = (value: string): string | null =>
    value.trim() === "" ? null : value.trim();

type TrialCard = "default" | "required" | "none";

function PlanEditor({
    plan,
    trialDefaultRequiresCard,
    onDone,
}: {
    plan: AdminPlan;
    trialDefaultRequiresCard: boolean;
    onDone: () => void;
}) {
    const form = useForm({
        name: plan.name,
        max_servers: plan.maxServers?.toString() ?? "",
        max_apps: plan.maxApps?.toString() ?? "",
        max_deploys_per_month: plan.maxDeploysPerMonth?.toString() ?? "",
        max_members: plan.maxMembers?.toString() ?? "",
        max_databases: plan.maxDatabases?.toString() ?? "",
        max_domains: plan.maxDomains?.toString() ?? "",
        max_backup_schedules: plan.maxBackupSchedules?.toString() ?? "",
        max_backup_retention_days:
            plan.maxBackupRetentionDays?.toString() ?? "",
        max_api_tokens: plan.maxApiTokens?.toString() ?? "",
        api_requests_per_minute: plan.apiRequestsPerMinute.toString(),
        api_access: plan.apiAccess,
        ip_allowlist: plan.ipAllowlist,
        hourly_backups: plan.hourlyBackups,
        priority_support: plan.prioritySupport,
        build_boost: plan.buildBoost,
        build_boost_free_minutes: plan.buildBoostFreeMinutes.toString(),
        price_monthly: plan.priceMonthly ?? "",
        stripe_price_id: plan.stripePriceId ?? "",
        price_yearly: plan.priceYearly ?? "",
        yearly_stripe_price_id: plan.yearlyStripePriceId ?? "",
        price_lifetime: plan.priceLifetime ?? "",
        lifetime_stripe_price_id: plan.lifetimeStripePriceId ?? "",
        trial_days: plan.trialDays.toString(),
        trial_card: (plan.trialRequiresCard === null
            ? "default"
            : plan.trialRequiresCard
              ? "required"
              : "none") as TrialCard,
        is_active: plan.isActive,
    });
    // The number a limit goes back to when "Unlimited" is switched off.
    const [lastNumber, setLastNumber] = useState<Record<string, string>>({});

    const save = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            max_servers: toLimit(data.max_servers),
            max_apps: toLimit(data.max_apps),
            max_deploys_per_month: toLimit(data.max_deploys_per_month),
            max_members: toLimit(data.max_members),
            max_databases: toLimit(data.max_databases),
            max_domains: toLimit(data.max_domains),
            max_backup_schedules: toLimit(data.max_backup_schedules),
            max_backup_retention_days: toLimit(data.max_backup_retention_days),
            max_api_tokens: toLimit(data.max_api_tokens),
            api_requests_per_minute: Number(data.api_requests_per_minute),
            price_monthly: orNull(data.price_monthly),
            stripe_price_id: orNull(data.stripe_price_id),
            price_yearly: orNull(data.price_yearly),
            yearly_stripe_price_id: orNull(data.yearly_stripe_price_id),
            price_lifetime: orNull(data.price_lifetime),
            lifetime_stripe_price_id: orNull(data.lifetime_stripe_price_id),
            trial_days:
                data.trial_days.trim() === "" ? 0 : Number(data.trial_days),
            trial_requires_card:
                data.trial_card === "default"
                    ? null
                    : data.trial_card === "required",
        }));
        form.put(`/admin/plans/${plan.ulid}`, {
            preserveScroll: true,
            onSuccess: onDone,
        });
    };

    const id = (key: string) => `${plan.slug}-${key}`;

    const limit = (key: LimitKey, label: string, unit?: string) => {
        const unlimited = form.data[key] === "";

        return (
            <div className="grid gap-1.5">
                <div className="flex items-center justify-between gap-2">
                    <Label htmlFor={id(key)}>{label}</Label>
                    <label className="flex items-center gap-2 text-xs text-muted-foreground">
                        Unlimited
                        <Toggle
                            id={id(`${key}-unlimited`)}
                            label={`${label}: unlimited`}
                            checked={unlimited}
                            onChange={(on) => {
                                if (on) {
                                    setLastNumber((n) => ({
                                        ...n,
                                        [key]: form.data[key],
                                    }));
                                    form.setData(key, "");
                                } else {
                                    form.setData(
                                        key,
                                        lastNumber[key] ||
                                            (key === "max_backup_retention_days"
                                                ? "7"
                                                : "1"),
                                    );
                                }
                            }}
                        />
                    </label>
                </div>
                <div className="relative">
                    <Input
                        id={id(key)}
                        inputMode="numeric"
                        disabled={unlimited}
                        value={unlimited ? "" : form.data[key]}
                        placeholder={unlimited ? "Unlimited" : undefined}
                        onChange={(e) => form.setData(key, e.target.value)}
                        className={cn(unit && "pr-14")}
                    />
                    {unit && !unlimited ? (
                        <span className="pointer-events-none absolute inset-y-0 right-3 flex items-center text-xs text-muted-foreground">
                            {unit}
                        </span>
                    ) : null}
                </div>
                <InputError message={form.errors[key]} />
            </div>
        );
    };

    const feature = (key: FeatureKey, label: string, hint: string) => (
        <div className="flex items-start justify-between gap-4">
            <div>
                <Label htmlFor={id(key)}>{label}</Label>
                <p className="text-xs text-muted-foreground">{hint}</p>
            </div>
            <Toggle
                id={id(key)}
                label={label}
                checked={form.data[key]}
                onChange={(on) => form.setData(key, on)}
            />
        </div>
    );

    const price = (
        priceKey: "price_monthly" | "price_yearly" | "price_lifetime",
        stripeKey:
            | "stripe_price_id"
            | "yearly_stripe_price_id"
            | "lifetime_stripe_price_id",
        label: string,
    ) => (
        <div className="grid gap-1.5 sm:grid-cols-[8rem_1fr] sm:gap-3">
            <div className="grid gap-1.5">
                <Label htmlFor={id(priceKey)}>{label} ($)</Label>
                <Input
                    id={id(priceKey)}
                    inputMode="decimal"
                    value={form.data[priceKey]}
                    placeholder="—"
                    onChange={(e) => form.setData(priceKey, e.target.value)}
                />
                <InputError message={form.errors[priceKey]} />
            </div>
            <div className="grid gap-1.5">
                <Label htmlFor={id(stripeKey)}>Stripe price ID</Label>
                <Input
                    id={id(stripeKey)}
                    className="font-mono text-sm"
                    value={form.data[stripeKey]}
                    placeholder="price_…"
                    onChange={(e) => form.setData(stripeKey, e.target.value)}
                />
                <InputError message={form.errors[stripeKey]} />
            </div>
        </div>
    );

    return (
        <form onSubmit={save} className="flex min-h-0 flex-1 flex-col">
            <div className="flex flex-1 flex-col gap-6 overflow-y-auto px-4 pb-4">
                <Section title="Plan">
                    <div className="grid gap-1.5">
                        <Label htmlFor={id("name")}>Name</Label>
                        <Input
                            id={id("name")}
                            value={form.data.name}
                            onChange={(e) =>
                                form.setData("name", e.target.value)
                            }
                        />
                        <InputError message={form.errors.name} />
                    </div>
                    {feature(
                        "is_active",
                        "Offered to customers",
                        plan.slug === "free"
                            ? "Free is where teams without a subscription land, so it stays offered."
                            : "Off hides the plan from new customers. Teams already on it keep it.",
                    )}
                    <InputError message={form.errors.is_active} />
                </Section>

                <Section
                    title="Pricing"
                    description="A term goes on sale once it has its Stripe price. Yearly needs a price billed every year; lifetime a one-time price."
                >
                    {price("price_monthly", "stripe_price_id", "Monthly")}
                    {price("price_yearly", "yearly_stripe_price_id", "Yearly")}
                    {price(
                        "price_lifetime",
                        "lifetime_stripe_price_id",
                        "Lifetime",
                    )}
                    <div className="grid gap-1.5 sm:grid-cols-[8rem_1fr] sm:items-start sm:gap-3">
                        <div className="grid gap-1.5">
                            <Label htmlFor={id("trial")}>Free trial</Label>
                            <div className="relative">
                                <Input
                                    id={id("trial")}
                                    inputMode="numeric"
                                    value={form.data.trial_days}
                                    placeholder="0"
                                    className="pr-12"
                                    onChange={(e) =>
                                        form.setData(
                                            "trial_days",
                                            e.target.value,
                                        )
                                    }
                                />
                                <span className="pointer-events-none absolute inset-y-0 right-3 flex items-center text-xs text-muted-foreground">
                                    days
                                </span>
                            </div>
                            <InputError message={form.errors.trial_days} />
                        </div>
                        <p className="text-xs text-muted-foreground sm:mt-7">
                            Days on the plan before the first charge; 0 for
                            none. One trial per team and per owner; teams that
                            had a paid plan get none.
                        </p>
                    </div>
                    <div className="grid gap-1.5 sm:grid-cols-[8rem_1fr] sm:items-start sm:gap-3">
                        <div className="grid gap-1.5">
                            <Label htmlFor={id("trial-card")}>
                                Card for trial
                            </Label>
                            <Select
                                value={form.data.trial_card}
                                onValueChange={(value) =>
                                    form.setData(
                                        "trial_card",
                                        value as TrialCard,
                                    )
                                }
                            >
                                <SelectTrigger id={id("trial-card")}>
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="default">
                                        Default (
                                        {trialDefaultRequiresCard
                                            ? "required"
                                            : "not required"}
                                        )
                                    </SelectItem>
                                    <SelectItem value="required">
                                        Required
                                    </SelectItem>
                                    <SelectItem value="none">
                                        Not required
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                            <InputError
                                message={
                                    (
                                        form.errors as Partial<
                                            Record<string, string>
                                        >
                                    ).trial_requires_card
                                }
                            />
                        </div>
                        <p className="text-xs text-muted-foreground sm:mt-7">
                            Required: the trial starts in Stripe Checkout and
                            the card is charged when it ends unless the customer
                            cancels. Not required: it starts at once; without a
                            card by the end, the team moves to Free and keeps
                            what it has.
                        </p>
                    </div>
                </Section>

                <Section
                    title="Resources"
                    description="How many a team can have at once."
                >
                    <div className="grid gap-4 sm:grid-cols-2">
                        {limit("max_servers", "Servers")}
                        {limit("max_apps", "Apps")}
                        {limit("max_members", "Members")}
                        {limit("max_databases", "Databases")}
                        {limit("max_domains", "Custom domains")}
                        {limit("max_deploys_per_month", "Deploys a month")}
                    </div>
                </Section>

                <Section title="Backups">
                    <div className="grid gap-4 sm:grid-cols-2">
                        {limit("max_backup_schedules", "Backup schedules")}
                        {limit(
                            "max_backup_retention_days",
                            "Longest retention",
                            "days",
                        )}
                    </div>
                    {feature(
                        "hourly_backups",
                        "Hourly backups",
                        "Without it, schedules run daily or weekly.",
                    )}
                </Section>

                <Section title="API">
                    {feature(
                        "api_access",
                        "API access",
                        "Lets the team create API tokens.",
                    )}
                    <div className="grid gap-4 sm:grid-cols-2">
                        {limit("max_api_tokens", "API tokens")}
                        <div className="grid gap-1.5">
                            <Label htmlFor={id("api-rate")}>
                                Requests a minute
                            </Label>
                            <Input
                                id={id("api-rate")}
                                inputMode="numeric"
                                value={form.data.api_requests_per_minute}
                                onChange={(e) =>
                                    form.setData(
                                        "api_requests_per_minute",
                                        e.target.value,
                                    )
                                }
                            />
                            <InputError
                                message={form.errors.api_requests_per_minute}
                            />
                        </div>
                    </div>
                </Section>

                <Section title="Features">
                    {feature(
                        "ip_allowlist",
                        "IP allowlist",
                        "Lets the team limit sign-ins to its own IP addresses.",
                    )}
                    {feature(
                        "priority_support",
                        "Priority support",
                        "Shown to customers on the plan comparison.",
                    )}
                    {feature(
                        "build_boost",
                        "Build boost",
                        "Lets the team build Node apps on a temporary machine, billed per minute.",
                    )}
                    {form.data.build_boost ? (
                        <div className="grid gap-1.5 sm:max-w-xs">
                            <Label htmlFor={id("boost-free")}>
                                Free boost minutes a month
                            </Label>
                            <Input
                                id={id("boost-free")}
                                inputMode="numeric"
                                value={form.data.build_boost_free_minutes}
                                onChange={(e) =>
                                    form.setData(
                                        "build_boost_free_minutes",
                                        e.target.value,
                                    )
                                }
                            />
                            <InputError
                                message={form.errors.build_boost_free_minutes}
                            />
                        </div>
                    ) : null}
                </Section>
            </div>
            <SheetFooter className="border-t">
                <p className="text-xs text-muted-foreground">
                    Changes apply at once to the{" "}
                    {plan.teams === 1 ? "1 team" : `${plan.teams} teams`} on{" "}
                    {plan.name}. Teams over a new limit keep what they have but
                    can&apos;t add more.
                </p>
                <Button disabled={form.processing || !form.isDirty}>
                    Save {plan.name}
                </Button>
            </SheetFooter>
        </form>
    );
}

export default function AdminPlans({
    plans,
    settings,
    trialSettings,
    usagePriceProblem,
    managed,
}: {
    plans: AdminPlan[];
    settings: {
        graceDays: number;
        deleteAfterDays: number;
        thresholdDollars: string;
    };
    trialSettings: { requiresCard: boolean };
    usagePriceProblem: string | null;
    managed: { plans: ManagedPlan[]; sizes: ManagedSize[] };
}) {
    const [editing, setEditing] = useState<string | null>(null);
    // The plan shown in the panel: kept while it slides closed, so it doesn't empty first.
    const [shown, setShown] = useState<string | null>(null);
    const shownPlan = plans.find((p) => p.ulid === shown) ?? null;
    const form = useForm({
        grace_days: settings.graceDays,
        delete_after_days: settings.deleteAfterDays,
        threshold_dollars: settings.thresholdDollars,
    });
    const trialForm = useForm({
        trial_requires_card: trialSettings.requiresCard,
    });

    return (
        <>
            <Head title="Plans" />
            <div className="flex flex-1 flex-col gap-10 p-6 lg:p-8">
                <div>
                    <h1 className="text-3xl font-semibold tracking-tight">
                        Plans
                    </h1>
                    <p className="mt-1 max-w-prose text-muted-foreground">
                        What each plan includes and costs. Limits apply at once
                        to every team on the plan; teams over a limit keep what
                        they have but can&apos;t add more.
                    </p>
                </div>
                {usagePriceProblem ? (
                    <div
                        role="alert"
                        className="max-w-4xl rounded-lg border border-caution/50 bg-caution/10 p-4 text-sm"
                    >
                        <p className="font-semibold text-caution">
                            Checkout is blocked
                        </p>
                        <p className="mt-1">
                            {usagePriceProblem} Set STRIPE_USAGE_PRICE to a USD
                            metered price of 0.001 cents per unit on the usage
                            meter.
                        </p>
                    </div>
                ) : null}

                <section className="flex max-w-6xl flex-col gap-3">
                    <div>
                        <h2 className="text-xl font-semibold tracking-tight">
                            Platform plans
                        </h2>
                        <p className="mt-1 max-w-prose text-sm text-muted-foreground">
                            What a team pays for the platform: own-provider and
                            connected servers, apps, members and features.
                            Managed servers are billed separately, below.
                        </p>
                    </div>
                    <PlanTable
                        plans={plans}
                        onEdit={(plan) => {
                            setShown(plan.ulid);
                            setEditing(plan.ulid);
                        }}
                    />
                </section>

                <ManagedPlansAdmin
                    plans={managed.plans}
                    sizes={managed.sizes}
                />

                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        trialForm.put("/admin/plans/trial-settings", {
                            preserveScroll: true,
                        });
                    }}
                    className="flex max-w-4xl flex-col gap-4 rounded-lg border bg-card p-5"
                >
                    <h2 className="text-base font-semibold">Free trials</h2>
                    <p className="text-sm text-muted-foreground">
                        Each plan sets its trial length, and may override
                        whether a card is needed. A team gets one trial, and so
                        does its owner across all their teams; teams that had a
                        paid plan get none. Owners are emailed a few days before
                        a trial ends and when it ends.
                    </p>
                    <div className="flex items-start gap-3">
                        <Toggle
                            id="trial-requires-card"
                            label="Require a card for free trials"
                            checked={trialForm.data.trial_requires_card}
                            onChange={(on) =>
                                trialForm.setData("trial_requires_card", on)
                            }
                        />
                        <div className="grid gap-0.5">
                            <Label htmlFor="trial-requires-card">
                                Require a card for free trials by default
                            </Label>
                            <p className="text-xs text-muted-foreground">
                                {trialForm.data.trial_requires_card
                                    ? "Trials start in Stripe Checkout; the card is charged when the trial ends unless the customer cancels."
                                    : "Trials start at once without a card. Teams that add none by the end move to Free; nothing is deleted."}
                            </p>
                            <InputError
                                message={trialForm.errors.trial_requires_card}
                            />
                        </div>
                    </div>
                    <div>
                        <Button
                            disabled={
                                trialForm.processing || !trialForm.isDirty
                            }
                        >
                            Save trial settings
                        </Button>
                    </div>
                </form>

                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.put("/admin/plans/settings", {
                            preserveScroll: true,
                        });
                    }}
                    className="flex max-w-4xl flex-col gap-4 rounded-lg border bg-card p-5"
                >
                    <h2 className="text-base font-semibold">Unpaid invoices</h2>
                    <p className="text-sm text-muted-foreground">
                        After a failed payment, managed servers keep running for
                        the grace period, are then powered off, and are deleted
                        after the second period. Owners are emailed at each
                        step.
                    </p>
                    <div className="grid gap-4 sm:grid-cols-3">
                        <div className="grid gap-1.5">
                            <Label htmlFor="grace">Grace period (days)</Label>
                            <Input
                                id="grace"
                                type="number"
                                min={1}
                                value={form.data.grace_days}
                                onChange={(e) =>
                                    form.setData(
                                        "grace_days",
                                        Number(e.target.value),
                                    )
                                }
                            />
                            <InputError message={form.errors.grace_days} />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="delete">
                                Delete after (days powered off)
                            </Label>
                            <Input
                                id="delete"
                                type="number"
                                min={1}
                                value={form.data.delete_after_days}
                                onChange={(e) =>
                                    form.setData(
                                        "delete_after_days",
                                        Number(e.target.value),
                                    )
                                }
                            />
                            <InputError
                                message={form.errors.delete_after_days}
                            />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="threshold">
                                Charge early at ($)
                            </Label>
                            <Input
                                id="threshold"
                                inputMode="decimal"
                                value={form.data.threshold_dollars}
                                onChange={(e) =>
                                    form.setData(
                                        "threshold_dollars",
                                        e.target.value,
                                    )
                                }
                            />
                            <InputError
                                message={form.errors.threshold_dollars}
                            />
                        </div>
                    </div>
                    <div>
                        <Button disabled={form.processing || !form.isDirty}>
                            Save settings
                        </Button>
                    </div>
                </form>
            </div>

            <Sheet
                open={editing !== null}
                onOpenChange={(open) => !open && setEditing(null)}
            >
                <SheetContent className="w-full gap-0 sm:max-w-xl">
                    {shownPlan ? (
                        <>
                            <SheetHeader>
                                <SheetTitle>Edit {shownPlan.name}</SheetTitle>
                                <SheetDescription>
                                    Leave a limit on Unlimited for no cap.
                                </SheetDescription>
                            </SheetHeader>
                            <PlanEditor
                                key={shownPlan.ulid}
                                plan={shownPlan}
                                trialDefaultRequiresCard={
                                    trialSettings.requiresCard
                                }
                                onDone={() => setEditing(null)}
                            />
                        </>
                    ) : null}
                </SheetContent>
            </Sheet>
        </>
    );
}
