import { router } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import { type FormEvent, useCallback, useEffect, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    AlertStatusBadge,
    SeverityBadge,
    timeAgo,
} from '@/components/upentra/alert-badges';
import { formatRate } from '@/components/upentra/metric-chart';
import type { AlertRow, AlertSeverity } from '@/types/alerts';

type Rule = {
    ulid: string;
    metric: string;
    metricLabel: string;
    isPercent: boolean;
    threshold: number;
    durationMinutes: number;
    severity: AlertSeverity;
    enabled: boolean;
};

type Health = {
    system: {
        os: string | null;
        kernel: string | null;
        cpuCores: number | null;
        partitions: Array<{ mount: string; totalGb: number; usedGb: number }>;
    };
    latest: {
        recordedAt: string;
        uptimeSeconds: number | null;
        load1: number;
        load5: number | null;
        load15: number | null;
        processes: number | null;
        swapUsedMb: number | null;
        swapTotalMb: number | null;
        diskReadBps: number | null;
        diskWriteBps: number | null;
    } | null;
    rules: Rule[];
    alerts: AlertRow[];
    metrics: Array<{ value: string; label: string; isPercent: boolean }>;
    canManage: boolean;
};

const DASH = '—';

function formatUptime(seconds: number | null): string {
    if (seconds === null) {
        return DASH;
    }
    const days = Math.floor(seconds / 86400);
    const hours = Math.floor((seconds % 86400) / 3600);
    const minutes = Math.floor((seconds % 3600) / 60);
    return days > 0 ? `${days}d ${hours}h` : `${hours}h ${minutes}m`;
}

function Fact({ label, value }: { label: string; value: string }) {
    return (
        <div className="min-w-0">
            <dt className="text-xs text-muted-foreground">{label}</dt>
            <dd className="truncate text-sm font-medium" title={value}>
                {value}
            </dd>
        </div>
    );
}

/**
 * System facts, open alerts and alert thresholds for one server. All values come from
 * the agent; anything an older agent doesn't send shows as a dash.
 */
export function ServerHealth({ serverUlid }: { serverUlid: string }) {
    const [health, setHealth] = useState<Health | null>(null);
    const [failed, setFailed] = useState(false);
    const [form, setForm] = useState({
        metric: 'cpu',
        threshold: '90',
        duration_minutes: '5',
        severity: 'warning',
    });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);

    const load = useCallback(() => {
        fetch(`/servers/${serverUlid}/health`, {
            headers: { Accept: 'application/json' },
        })
            .then((r) => (r.ok ? r.json() : Promise.reject(r)))
            .then((body: Health) => {
                setHealth(body);
                setFailed(false);
            })
            .catch(() => setFailed(true));
    }, [serverUlid]);

    useEffect(() => {
        load();
        const timer = window.setInterval(load, 60_000);
        return () => window.clearInterval(timer);
    }, [load]);

    const options = { preserveScroll: true, preserveState: true };

    const addRule = (e: FormEvent) => {
        e.preventDefault();
        setSaving(true);
        router.post(`/servers/${serverUlid}/alert-rules`, form, {
            ...options,
            onError: (errs) => setErrors(errs),
            onSuccess: () => setErrors({}),
            onFinish: () => {
                setSaving(false);
                load();
            },
        });
    };

    const toggleRule = (rule: Rule) =>
        router.put(
            `/servers/${serverUlid}/alert-rules/${rule.ulid}`,
            {
                metric: rule.metric,
                threshold: rule.threshold,
                duration_minutes: rule.durationMinutes,
                severity: rule.severity,
                enabled: !rule.enabled,
            },
            { ...options, onFinish: load },
        );

    const deleteRule = (rule: Rule) => {
        if (window.confirm(`Delete the ${rule.metricLabel} alert rule?`)) {
            router.delete(`/servers/${serverUlid}/alert-rules/${rule.ulid}`, {
                ...options,
                onFinish: load,
            });
        }
    };

    if (failed && !health) {
        return (
            <p className="text-sm text-destructive">
                Couldn&apos;t load server health.
            </p>
        );
    }

    if (!health) {
        return <p className="text-sm text-muted-foreground">Loading health…</p>;
    }

    const { system, latest } = health;
    const selectedMetric = health.metrics.find((m) => m.value === form.metric);

    return (
        <div className="flex flex-col gap-6">
            <section
                aria-labelledby="system-title"
                className="rounded-xl border bg-card p-5 shadow-2xs"
            >
                <div className="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 id="system-title" className="text-base font-semibold">
                        System
                    </h2>
                    {latest ? (
                        <span className="text-xs text-muted-foreground">
                            Last sample {timeAgo(latest.recordedAt)}
                        </span>
                    ) : null}
                </div>
                <dl className="mt-4 grid gap-4 sm:grid-cols-3 lg:grid-cols-5">
                    <Fact label="Operating system" value={system.os ?? DASH} />
                    <Fact label="Kernel" value={system.kernel ?? DASH} />
                    <Fact
                        label="CPU cores"
                        value={system.cpuCores?.toString() ?? DASH}
                    />
                    <Fact
                        label="Uptime"
                        value={formatUptime(latest?.uptimeSeconds ?? null)}
                    />
                    <Fact
                        label="Processes"
                        value={latest?.processes?.toString() ?? DASH}
                    />
                    <Fact
                        label="Load 1 / 5 / 15 min"
                        value={
                            latest
                                ? [latest.load1, latest.load5, latest.load15]
                                      .map((v) =>
                                          v === null ? DASH : v.toFixed(2),
                                      )
                                      .join(' / ')
                                : DASH
                        }
                    />
                    <Fact
                        label="Swap"
                        value={
                            latest?.swapTotalMb
                                ? `${latest.swapUsedMb ?? 0} / ${latest.swapTotalMb} MB`
                                : latest?.swapTotalMb === 0
                                  ? 'None'
                                  : DASH
                        }
                    />
                    <Fact
                        label="Disk read"
                        value={
                            latest?.diskReadBps != null
                                ? formatRate(latest.diskReadBps)
                                : DASH
                        }
                    />
                    <Fact
                        label="Disk write"
                        value={
                            latest?.diskWriteBps != null
                                ? formatRate(latest.diskWriteBps)
                                : DASH
                        }
                    />
                </dl>

                {system.partitions.length > 0 ? (
                    <div className="mt-5">
                        <h3 className="text-sm font-medium">Partitions</h3>
                        <ul className="mt-2 space-y-2">
                            {system.partitions.map((p) => {
                                const pct =
                                    p.totalGb > 0
                                        ? Math.round(
                                              (p.usedGb / p.totalGb) * 100,
                                          )
                                        : 0;
                                return (
                                    <li key={p.mount} className="text-xs">
                                        <div className="flex justify-between gap-3">
                                            <span className="truncate font-mono">
                                                {p.mount}
                                            </span>
                                            <span className="shrink-0 text-muted-foreground tabular-nums">
                                                {p.usedGb.toFixed(1)} /{' '}
                                                {p.totalGb.toFixed(1)} GB ·{' '}
                                                {pct}%
                                            </span>
                                        </div>
                                        <div
                                            className="mt-1 h-1.5 overflow-hidden rounded-full bg-muted"
                                            role="progressbar"
                                            aria-label={`${p.mount} used`}
                                            aria-valuenow={pct}
                                            aria-valuemin={0}
                                            aria-valuemax={100}
                                        >
                                            <div
                                                className={
                                                    pct >= 90
                                                        ? 'h-full bg-red-500'
                                                        : 'h-full bg-primary'
                                                }
                                                style={{ width: `${pct}%` }}
                                            />
                                        </div>
                                    </li>
                                );
                            })}
                        </ul>
                    </div>
                ) : null}

                {!system.os && !latest?.processes ? (
                    <p className="mt-4 text-xs text-muted-foreground">
                        This server&apos;s agent doesn&apos;t send the extended
                        fields yet. Update the agent to see OS, partitions, swap
                        and disk IO.
                    </p>
                ) : null}
            </section>

            <section
                aria-labelledby="alerts-title"
                className="rounded-xl border bg-card p-5 shadow-2xs"
            >
                <h2 id="alerts-title" className="text-base font-semibold">
                    Alerts
                </h2>

                {health.alerts.length === 0 ? (
                    <p className="mt-2 text-sm text-muted-foreground">
                        No unresolved alerts for this server.
                    </p>
                ) : (
                    <ul className="mt-3 divide-y">
                        {health.alerts.map((a) => (
                            <li
                                key={a.ulid}
                                className="flex flex-wrap items-center gap-2 py-2.5 text-sm"
                            >
                                <SeverityBadge severity={a.severity} />
                                <AlertStatusBadge status={a.status} />
                                <span className="font-medium">{a.title}</span>
                                <span className="ml-auto text-xs text-muted-foreground">
                                    {timeAgo(a.openedAt)}
                                </span>
                            </li>
                        ))}
                    </ul>
                )}

                <h3 className="mt-6 text-sm font-semibold">Alert rules</h3>
                <p className="text-xs text-muted-foreground">
                    An alert opens when the average over the window reaches the
                    threshold, and resolves when it drops below.
                </p>

                {health.rules.length === 0 ? (
                    <p className="mt-3 text-sm text-muted-foreground">
                        No rules yet.
                    </p>
                ) : (
                    <ul className="mt-3 divide-y rounded-lg border">
                        {health.rules.map((rule) => (
                            <li
                                key={rule.ulid}
                                className="flex flex-wrap items-center gap-3 px-3 py-2.5 text-sm"
                            >
                                <SeverityBadge severity={rule.severity} />
                                <span
                                    className={
                                        rule.enabled
                                            ? ''
                                            : 'text-muted-foreground line-through'
                                    }
                                >
                                    {rule.metricLabel} ≥ {rule.threshold}
                                    {rule.isPercent ? '%' : ''} for{' '}
                                    {rule.durationMinutes} min
                                </span>
                                {health.canManage ? (
                                    <div className="ml-auto flex items-center gap-1">
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            onClick={() => toggleRule(rule)}
                                        >
                                            {rule.enabled
                                                ? 'Disable'
                                                : 'Enable'}
                                        </Button>
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            className="size-8"
                                            aria-label={`Delete ${rule.metricLabel} rule`}
                                            onClick={() => deleteRule(rule)}
                                        >
                                            <Trash2 className="size-4" />
                                        </Button>
                                    </div>
                                ) : null}
                            </li>
                        ))}
                    </ul>
                )}

                {health.canManage ? (
                    <form
                        onSubmit={addRule}
                        className="mt-4 flex flex-wrap items-end gap-3"
                    >
                        <label className="flex flex-col gap-1 text-xs text-muted-foreground">
                            Metric
                            <select
                                value={form.metric}
                                onChange={(e) =>
                                    setForm({
                                        ...form,
                                        metric: e.target.value,
                                    })
                                }
                                className="h-9 rounded-md border border-input bg-background px-2 text-sm text-foreground"
                            >
                                {health.metrics.map((m) => (
                                    <option key={m.value} value={m.value}>
                                        {m.label}
                                    </option>
                                ))}
                            </select>
                        </label>
                        <label className="flex flex-col gap-1 text-xs text-muted-foreground">
                            Threshold
                            {selectedMetric?.isPercent ? ' (%)' : ''}
                            <Input
                                type="number"
                                min={0}
                                step="0.1"
                                value={form.threshold}
                                onChange={(e) =>
                                    setForm({
                                        ...form,
                                        threshold: e.target.value,
                                    })
                                }
                                className="h-9 w-24"
                            />
                        </label>
                        <label className="flex flex-col gap-1 text-xs text-muted-foreground">
                            For (minutes)
                            <Input
                                type="number"
                                min={1}
                                max={60}
                                value={form.duration_minutes}
                                onChange={(e) =>
                                    setForm({
                                        ...form,
                                        duration_minutes: e.target.value,
                                    })
                                }
                                className="h-9 w-24"
                            />
                        </label>
                        <label className="flex flex-col gap-1 text-xs text-muted-foreground">
                            Severity
                            <select
                                value={form.severity}
                                onChange={(e) =>
                                    setForm({
                                        ...form,
                                        severity: e.target.value,
                                    })
                                }
                                className="h-9 rounded-md border border-input bg-background px-2 text-sm text-foreground"
                            >
                                <option value="warning">Warning</option>
                                <option value="critical">Critical</option>
                            </select>
                        </label>
                        <Button type="submit" size="sm" disabled={saving}>
                            Add rule
                        </Button>
                        <div className="w-full">
                            <InputError
                                message={
                                    errors.threshold ??
                                    errors.duration_minutes ??
                                    errors.metric ??
                                    errors.severity
                                }
                            />
                        </div>
                    </form>
                ) : null}
            </section>
        </div>
    );
}
