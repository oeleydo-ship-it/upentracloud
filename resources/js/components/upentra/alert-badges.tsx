import { cn } from '@/lib/utils';
import type { AlertSeverity, AlertStatus } from '@/types/alerts';

export function SeverityBadge({ severity }: { severity: AlertSeverity }) {
    return (
        <span
            className={cn(
                'inline-flex rounded-full px-2 py-0.5 text-[11px] font-semibold',
                severity === 'critical'
                    ? 'bg-red-500/15 text-red-700 dark:text-red-400'
                    : 'bg-amber-500/15 text-amber-700 dark:text-amber-400',
            )}
        >
            {severity === 'critical' ? 'Critical' : 'Warning'}
        </span>
    );
}

export function AlertStatusBadge({ status }: { status: AlertStatus }) {
    return (
        <span
            className={cn(
                'inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium',
                status === 'open' && 'bg-primary/10 text-primary',
                status === 'acknowledged' && 'bg-muted text-foreground',
                status === 'resolved' &&
                    'bg-emerald-500/15 text-emerald-700 dark:text-emerald-400',
            )}
        >
            {status.charAt(0).toUpperCase() + status.slice(1)}
        </span>
    );
}

export function timeAgo(iso: string): string {
    const seconds = Math.round((Date.now() - new Date(iso).getTime()) / 1000);
    const rtf = new Intl.RelativeTimeFormat(undefined, { numeric: 'auto' });
    const steps: Array<[number, Intl.RelativeTimeFormatUnit]> = [
        [60, 'second'],
        [60, 'minute'],
        [24, 'hour'],
        [30, 'day'],
        [12, 'month'],
    ];
    let value = seconds;
    for (const [size, unit] of steps) {
        if (Math.abs(value) < size) {
            return rtf.format(-value, unit);
        }
        value = Math.round(value / size);
    }
    return rtf.format(-value, 'year');
}
