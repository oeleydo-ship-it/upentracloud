import { useEffect, useState } from 'react';
import { MetricChart } from '@/components/upentra/metric-chart';
import { cn } from '@/lib/utils';
import type { MetricPoint, MetricRange } from '@/types/operate';

const RANGES: { value: MetricRange; label: string }[] = [
    { value: '1h', label: '1 hour' },
    { value: '24h', label: '24 hours' },
    { value: '7d', label: '7 days' },
    { value: '30d', label: '30 days' },
    { value: '1y', label: '1 year' },
];

/** CPU, memory, disk and network graphs. The last hour refreshes every 30 s. */
export function ServerMetrics({ serverUlid }: { serverUlid: string }) {
    const [range, setRange] = useState<MetricRange>('24h');
    const [points, setPoints] = useState<MetricPoint[] | null>(null);
    const [failed, setFailed] = useState(false);

    useEffect(() => {
        const controller = new AbortController();
        const load = () =>
            fetch(`/servers/${serverUlid}/metrics?range=${range}`, {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            })
                .then((response) =>
                    response.ok ? response.json() : Promise.reject(response),
                )
                .then((body: { points: MetricPoint[] }) => {
                    setPoints(body.points);
                    setFailed(false);
                })
                .catch(() => {
                    if (!controller.signal.aborted) {
                        setFailed(true);
                    }
                });

        setPoints(null);
        void load();
        const timer =
            range === '1h'
                ? window.setInterval(() => void load(), 30_000)
                : undefined;

        return () => {
            controller.abort();
            window.clearInterval(timer);
        };
    }, [serverUlid, range]);

    const longRange = ['7d', '30d', '1y'].includes(range);
    const data = points ?? [];

    return (
        <section aria-labelledby="graphs" className="flex flex-col gap-4">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <h2 id="graphs" className="text-base font-semibold">
                    Usage
                </h2>
                <div
                    role="group"
                    aria-label="Time range"
                    className="flex rounded-md border bg-card p-0.5"
                >
                    {RANGES.map((r) => (
                        <button
                            key={r.value}
                            type="button"
                            aria-pressed={range === r.value}
                            onClick={() => setRange(r.value)}
                            className={cn(
                                'rounded px-2.5 py-1 text-xs text-muted-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                                range === r.value &&
                                    'bg-graphite text-paper dark:bg-foreground dark:text-background',
                            )}
                        >
                            {r.label}
                        </button>
                    ))}
                </div>
            </div>
            {failed ? (
                <p className="text-sm text-muted-foreground">
                    Couldn't load the graphs. They'll retry when you switch
                    range.
                </p>
            ) : null}
            <div
                className={cn(
                    'grid gap-4 md:grid-cols-2',
                    points === null && 'opacity-60',
                )}
            >
                <MetricChart
                    title="CPU"
                    unit="percent"
                    points={data}
                    longRange={longRange}
                    series={[
                        { key: 'cpu', label: 'Average' },
                        { key: 'cpuMax', label: 'Peak' },
                    ]}
                />
                <MetricChart
                    title="Memory"
                    unit="percent"
                    points={data}
                    longRange={longRange}
                    series={[{ key: 'memoryPercent', label: 'Memory' }]}
                />
                <MetricChart
                    title="Disk"
                    unit="percent"
                    points={data}
                    longRange={longRange}
                    series={[{ key: 'diskPercent', label: 'Disk' }]}
                />
                <MetricChart
                    title="Network"
                    unit="rate"
                    points={data}
                    longRange={longRange}
                    series={[
                        { key: 'rxBps', label: 'In' },
                        { key: 'txBps', label: 'Out' },
                    ]}
                />
            </div>
        </section>
    );
}
