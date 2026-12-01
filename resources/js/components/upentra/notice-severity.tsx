import { cn } from '@/lib/utils';
import type { NoticeSeverity } from '@/types/inbox';

const TONE: Record<NoticeSeverity, string> = {
    critical: 'bg-red-500/15 text-red-700 dark:text-red-400',
    warning: 'bg-amber-500/15 text-amber-700 dark:text-amber-400',
    info: 'bg-primary/10 text-primary',
};

export function NoticeSeverityBadge({
    severity,
}: {
    severity: NoticeSeverity;
}) {
    return (
        <span
            className={cn(
                'inline-flex rounded-full px-2 py-0.5 text-[11px] font-semibold',
                TONE[severity],
            )}
        >
            {severity.charAt(0).toUpperCase() + severity.slice(1)}
        </span>
    );
}
