import { cn } from '@/lib/utils';

/** How much of a plan limit is used. Caution colour from 80% (the warning point) on. */
export function UsageBar({
    label,
    used,
    limit,
}: {
    label: string;
    used: number;
    limit: number | null;
}) {
    const full = limit !== null && used >= limit;
    const nearing =
        !full && limit !== null && limit > 0 && used >= Math.ceil(limit * 0.8);
    const percent =
        limit === null || limit === 0
            ? 0
            : Math.min(100, Math.round((used / limit) * 100));

    return (
        <div className="flex flex-col gap-1.5">
            <div className="flex items-baseline justify-between gap-2 text-sm">
                <span className="font-medium">{label}</span>
                <span className="text-muted-foreground tabular-nums">
                    {limit === null
                        ? `${used} · unlimited`
                        : `${used} of ${limit}`}
                </span>
            </div>
            {limit !== null ? (
                <div
                    role="meter"
                    aria-label={label}
                    aria-valuemin={0}
                    aria-valuemax={limit}
                    aria-valuenow={used}
                    className="h-1.5 overflow-hidden rounded-full bg-mist dark:bg-accent"
                >
                    <div
                        className={cn(
                            'h-full rounded-full bg-signal',
                            (full || nearing) && 'bg-caution',
                        )}
                        style={{ width: `${percent}%` }}
                    />
                </div>
            ) : null}
            {full ? (
                <span className="text-xs text-caution">Limit reached</span>
            ) : null}
        </div>
    );
}
