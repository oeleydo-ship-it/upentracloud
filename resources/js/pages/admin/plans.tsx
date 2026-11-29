import { Head, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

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
    priceMonthly: string | null;
    stripePriceId: string | null;
    isActive: boolean;
    available: boolean;
};

const limit = (value: string): number | null =>
    value.trim() === '' ? null : Number(value);

function PlanForm({ plan }: { plan: AdminPlan }) {
    const form = useForm({
        name: plan.name,
        max_servers: plan.maxServers?.toString() ?? '',
        max_apps: plan.maxApps?.toString() ?? '',
        max_deploys_per_month: plan.maxDeploysPerMonth?.toString() ?? '',
        max_members: plan.maxMembers?.toString() ?? '',
        max_databases: plan.maxDatabases?.toString() ?? '',
        max_domains: plan.maxDomains?.toString() ?? '',
        max_backup_schedules: plan.maxBackupSchedules?.toString() ?? '',
        max_backup_retention_days:
            plan.maxBackupRetentionDays?.toString() ?? '',
        max_api_tokens: plan.maxApiTokens?.toString() ?? '',
        api_requests_per_minute: plan.apiRequestsPerMinute.toString(),
        api_access: plan.apiAccess,
        ip_allowlist: plan.ipAllowlist,
        hourly_backups: plan.hourlyBackups,
        price_monthly: plan.priceMonthly ?? '',
        stripe_price_id: plan.stripePriceId ?? '',
        is_active: plan.isActive,
    });

    const save = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            max_servers: limit(data.max_servers),
            max_apps: limit(data.max_apps),
            max_deploys_per_month: limit(data.max_deploys_per_month),
            max_members: limit(data.max_members),
            max_databases: limit(data.max_databases),
            max_domains: limit(data.max_domains),
            max_backup_schedules: limit(data.max_backup_schedules),
            max_backup_retention_days: limit(data.max_backup_retention_days),
            max_api_tokens: limit(data.max_api_tokens),
            api_requests_per_minute: Number(data.api_requests_per_minute),
            price_monthly:
                data.price_monthly === '' ? null : data.price_monthly,
            stripe_price_id:
                data.stripe_price_id === '' ? null : data.stripe_price_id,
        }));
        form.put(`/admin/plans/${plan.ulid}`, { preserveScroll: true });
    };

    const field = (
        key:
            | 'max_servers'
            | 'max_apps'
            | 'max_deploys_per_month'
            | 'max_members'
            | 'max_databases'
            | 'max_domains'
            | 'max_backup_schedules'
            | 'max_backup_retention_days'
            | 'max_api_tokens',
        label: string,
    ) => (
        <div className="grid gap-1.5">
            <Label htmlFor={`${plan.slug}-${key}`}>{label}</Label>
            <Input
                id={`${plan.slug}-${key}`}
                inputMode="numeric"
                value={form.data[key]}
                placeholder="Unlimited"
                onChange={(e) => form.setData(key, e.target.value)}
            />
            <InputError message={form.errors[key]} />
        </div>
    );

    const feature = (
        key: 'api_access' | 'ip_allowlist' | 'hourly_backups',
        label: string,
    ) => (
        <label className="flex items-center gap-2 text-sm">
            <input
                type="checkbox"
                checked={form.data[key]}
                onChange={(e) => form.setData(key, e.target.checked)}
                className="accent-[var(--signal)]"
            />
            {label}
        </label>
    );

    return (
        <form
            onSubmit={save}
            className="flex flex-col gap-4 rounded-lg border bg-card p-5"
        >
            <div className="flex items-center justify-between gap-3">
                <h2 className="text-base font-semibold">{plan.name}</h2>
                <span className="text-xs text-muted-foreground">
                    {plan.available
                        ? 'On sale'
                        : 'Not on sale until its Stripe price is set'}
                </span>
            </div>
            <div className="grid gap-4 sm:grid-cols-4">
                {field('max_servers', 'Servers')}
                {field('max_apps', 'Apps')}
                {field('max_deploys_per_month', 'Deploys a month')}
                {field('max_members', 'Members')}
                {field('max_databases', 'Databases')}
                {field('max_domains', 'Custom domains')}
                {field('max_backup_schedules', 'Backup schedules')}
                {field('max_backup_retention_days', 'Backup retention (days)')}
                {field('max_api_tokens', 'API tokens')}
                <div className="grid gap-1.5">
                    <Label htmlFor={`${plan.slug}-api-rate`}>
                        API requests a minute
                    </Label>
                    <Input
                        id={`${plan.slug}-api-rate`}
                        inputMode="numeric"
                        value={form.data.api_requests_per_minute}
                        onChange={(e) =>
                            form.setData(
                                'api_requests_per_minute',
                                e.target.value,
                            )
                        }
                    />
                    <InputError message={form.errors.api_requests_per_minute} />
                </div>
            </div>
            <fieldset className="flex flex-wrap gap-x-6 gap-y-2">
                <legend className="mb-2 text-sm font-medium">Features</legend>
                {feature('api_access', 'API access')}
                {feature('ip_allowlist', 'IP allowlist')}
                {feature('hourly_backups', 'Hourly backups')}
            </fieldset>
            <div className="grid gap-4 sm:grid-cols-[10rem_1fr]">
                <div className="grid gap-1.5">
                    <Label htmlFor={`${plan.slug}-price`}>
                        Price a month ($)
                    </Label>
                    <Input
                        id={`${plan.slug}-price`}
                        inputMode="decimal"
                        value={form.data.price_monthly}
                        onChange={(e) =>
                            form.setData('price_monthly', e.target.value)
                        }
                    />
                    <InputError message={form.errors.price_monthly} />
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor={`${plan.slug}-stripe`}>
                        Stripe price ID
                    </Label>
                    <Input
                        id={`${plan.slug}-stripe`}
                        className="font-mono text-sm"
                        value={form.data.stripe_price_id}
                        placeholder="price_…"
                        onChange={(e) =>
                            form.setData('stripe_price_id', e.target.value)
                        }
                    />
                    <InputError message={form.errors.stripe_price_id} />
                </div>
            </div>
            <label className="flex items-center gap-2 text-sm">
                <input
                    type="checkbox"
                    checked={form.data.is_active}
                    onChange={(e) =>
                        form.setData('is_active', e.target.checked)
                    }
                    className="accent-[var(--signal)]"
                />
                Offered to customers
            </label>
            <InputError message={form.errors.is_active} />
            <div>
                <Button disabled={form.processing || !form.isDirty}>
                    Save {plan.name}
                </Button>
            </div>
        </form>
    );
}

export default function AdminPlans({
    plans,
    settings,
    usagePriceProblem,
}: {
    plans: AdminPlan[];
    settings: {
        graceDays: number;
        deleteAfterDays: number;
        thresholdDollars: string;
    };
    usagePriceProblem: string | null;
}) {
    const form = useForm({
        grace_days: settings.graceDays,
        delete_after_days: settings.deleteAfterDays,
        threshold_dollars: settings.thresholdDollars,
    });

    return (
        <>
            <Head title="Plans" />
            <div className="flex flex-1 flex-col gap-8 p-6 lg:p-8">
                <div>
                    <h1 className="text-3xl font-semibold tracking-tight">
                        Plans
                    </h1>
                    <p className="mt-1 max-w-prose text-muted-foreground">
                        Limits and features apply at once to every team on the
                        plan. Leave a limit empty for unlimited. Teams over a
                        limit, or that lose a feature, keep what they have but
                        can&apos;t add more. A plan goes on sale once it has a
                        Stripe price.
                    </p>
                </div>
                {usagePriceProblem ? (
                    <div
                        role="alert"
                        className="max-w-3xl rounded-lg border border-caution/50 bg-caution/10 p-4"
                    >
                        {usagePriceProblem} Nobody can check out until it&apos;s
                        fixed: STRIPE_USAGE_PRICE must be a USD metered price of
                        0.001 cents per unit on the usage meter.
                    </div>
                ) : null}
                <div className="flex max-w-4xl flex-col gap-4">
                    {plans.map((plan) => (
                        <PlanForm key={plan.ulid} plan={plan} />
                    ))}
                </div>

                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.put('/admin/plans/settings', {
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
                                        'grace_days',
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
                                        'delete_after_days',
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
                                        'threshold_dollars',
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
        </>
    );
}
