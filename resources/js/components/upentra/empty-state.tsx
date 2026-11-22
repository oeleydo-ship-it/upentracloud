import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

/**
 * An empty screen is an invitation to act: say what this place is for and
 * offer the next step.
 */
export function EmptyState({
    title,
    description,
    action,
    className,
}: {
    title: string;
    description: string;
    action?: ReactNode;
    className?: string;
}) {
    return (
        <section
            className={cn(
                'flex max-w-xl flex-col items-start gap-3 rounded-lg border border-dashed border-border bg-card p-8',
                className,
            )}
        >
            <h2 className="text-xl font-semibold tracking-tight">{title}</h2>
            <p className="text-[15px] leading-relaxed text-muted-foreground">
                {description}
            </p>
            {action ? <div className="pt-2">{action}</div> : null}
        </section>
    );
}
