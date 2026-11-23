import {
    Area,
    AreaChart,
    CartesianGrid,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';
import type { MetricPoint } from '@/types/operate';

type Unit = 'percent' | 'rate';

type Series = { key: keyof Omit<MetricPoint, 't'>; label: string };

/** Graphite and Signal Blue only: status colours are kept for status (spec §17). */
const COLOURS = ['var(--color-signal)', 'var(--color-muted-foreground)'];

export function formatRate(bytesPerSecond: number): string {
    if (bytesPerSecond < 1024) {
        return `${Math.round(bytesPerSecond)} B/s`;
    }

    if (bytesPerSecond < 1024 * 1024) {
        return `${(bytesPerSecond / 1024).toFixed(1)} KB/s`;
    }

    return `${(bytesPerSecond / 1024 / 1024).toFixed(1)} MB/s`;
}

const format = (value: number, unit: Unit): string =>
    unit === 'percent' ? `${Math.round(value)}%` : formatRate(value);

const formatTime = (seconds: number, long: boolean): string =>
    new Date(seconds * 1000).toLocaleString(
        undefined,
        long
            ? { month: 'short', day: 'numeric' }
            : { hour: '2-digit', minute: '2-digit' },
    );

export function MetricChart({
    title,
    unit,
    points,
    series,
    longRange = false,
}: {
    title: string;
    unit: Unit;
    points: MetricPoint[];
    series: Series[];
    longRange?: boolean;
}) {
    const latest = points.at(-1);

    return (
        <figure className="flex flex-col gap-2 rounded-lg border bg-card p-4">
            <figcaption className="flex flex-wrap items-baseline justify-between gap-x-4">
                <span className="text-sm font-medium">{title}</span>
                {latest ? (
                    <span className="flex gap-3 text-sm text-muted-foreground tabular-nums">
                        {series.map((s) => (
                            <span key={s.key}>
                                {series.length > 1 ? `${s.label} ` : ''}
                                {format(latest[s.key], unit)}
                            </span>
                        ))}
                    </span>
                ) : null}
            </figcaption>
            {points.length === 0 ? (
                <p className="flex h-40 items-center justify-center text-sm text-muted-foreground">
                    No data for this range yet.
                </p>
            ) : (
                <div className="h-40" aria-hidden="true">
                    <ResponsiveContainer width="100%" height="100%">
                        <AreaChart
                            data={points}
                            margin={{ top: 4, right: 4, bottom: 0, left: 0 }}
                        >
                            <CartesianGrid
                                stroke="var(--color-border)"
                                vertical={false}
                            />
                            <XAxis
                                dataKey="t"
                                type="number"
                                domain={['dataMin', 'dataMax']}
                                tickFormatter={(t: number) =>
                                    formatTime(t, longRange)
                                }
                                tick={{
                                    fontSize: 11,
                                    fill: 'var(--color-muted-foreground)',
                                }}
                                stroke="var(--color-border)"
                                minTickGap={40}
                            />
                            <YAxis
                                width={unit === 'rate' ? 64 : 36}
                                domain={
                                    unit === 'percent' ? [0, 100] : [0, 'auto']
                                }
                                tickFormatter={(v: number) => format(v, unit)}
                                tick={{
                                    fontSize: 11,
                                    fill: 'var(--color-muted-foreground)',
                                }}
                                stroke="var(--color-border)"
                            />
                            <Tooltip
                                labelFormatter={(t) =>
                                    new Date(Number(t) * 1000).toLocaleString()
                                }
                                formatter={(value, name) => [
                                    format(Number(value), unit),
                                    String(name),
                                ]}
                                contentStyle={{
                                    background: 'var(--color-popover)',
                                    border: '1px solid var(--color-border)',
                                    borderRadius: 6,
                                    fontSize: 12,
                                }}
                            />
                            {series.map((s, i) => (
                                <Area
                                    key={s.key}
                                    dataKey={s.key}
                                    name={s.label}
                                    type="monotone"
                                    stroke={COLOURS[i % COLOURS.length]}
                                    fill={COLOURS[i % COLOURS.length]}
                                    fillOpacity={i === 0 ? 0.12 : 0}
                                    strokeWidth={1.5}
                                    isAnimationActive={false}
                                    dot={false}
                                />
                            ))}
                        </AreaChart>
                    </ResponsiveContainer>
                </div>
            )}
        </figure>
    );
}
