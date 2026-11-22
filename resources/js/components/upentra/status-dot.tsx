import { cn } from '@/lib/utils';

export type Status = 'ready' | 'running' | 'pending' | 'failed' | 'offline';

type Tone = 'live' | 'caution' | 'halt';

const tones: Record<Status, Tone> = {
    ready: 'live',
    running: 'caution',
    pending: 'caution',
    failed: 'halt',
    offline: 'halt',
};

const defaultLabels: Record<Status, string> = {
    ready: 'Ready',
    running: 'Running',
    pending: 'Pending',
    failed: 'Failed',
    offline: 'Offline',
};

const dotClass: Record<Tone, string> = {
    live: 'bg-live',
    caution: 'bg-caution',
    halt: 'bg-halt',
};

/**
 * Status indicator. Colour is never the only signal: the label is always rendered.
 */
export function StatusDot({
    status,
    label,
    className,
}: {
    status: Status;
    label?: string;
    className?: string;
}) {
    const tone = tones[status];

    return (
        <span
            data-tone={tone}
            className={cn(
                'inline-flex items-center gap-1.5 text-sm',
                className,
            )}
        >
            <span
                aria-hidden="true"
                className={cn('size-2 shrink-0 rounded-full', dotClass[tone])}
            />
            <span>{label ?? defaultLabels[status]}</span>
        </span>
    );
}
