import { cn } from '@/lib/utils';

export type StageStatus = 'pending' | 'running' | 'done' | 'failed' | 'skipped';

export type Stage = {
    key: string;
    label: string;
    status: StageStatus;
};

/** How the line segment leading into a station looks. */
type LineState = 'lit' | 'unlit' | 'stopped';

const stationClass: Record<StageStatus, string> = {
    done: 'border-live bg-live',
    running: 'border-caution bg-card motion-safe:animate-track-pulse',
    pending: 'border-border bg-card',
    failed: 'border-halt bg-halt',
    // Nothing to do for this app type: hollow, but the line runs through it.
    skipped: 'border-live border-dashed bg-card',
};

const lineClass: Record<LineState, string> = {
    lit: 'bg-live',
    unlit: 'bg-border',
    stopped:
        'bg-transparent border-l-2 sm:border-l-0 sm:border-t-2 border-dashed border-border',
};

/**
 * The deployment pipeline drawn as a line of stations that light up as each
 * stage runs. A failed stage stops the line: stations after it are drawn with
 * a broken connector.
 */
export function DeploymentTrack({
    stages,
    className,
}: {
    stages: Stage[];
    className?: string;
}) {
    const failedAt = stages.findIndex((stage) => stage.status === 'failed');

    const lineFor = (index: number): LineState => {
        if (failedAt !== -1 && index > failedAt) {
            return 'stopped';
        }

        const previous = stages[index - 1];

        return previous && ['done', 'skipped'].includes(previous.status)
            ? 'lit'
            : 'unlit';
    };

    return (
        <ol
            aria-label="Deployment progress"
            // Vertical on narrow screens, horizontal from `sm` up.
            className={cn(
                'flex w-full flex-col gap-4 sm:flex-row sm:items-start sm:gap-0',
                className,
            )}
        >
            {stages.map((stage, index) => {
                const isCurrent = stage.status === 'running' && failedAt === -1;

                return (
                    <li
                        key={stage.key}
                        data-status={stage.status}
                        data-line={index === 0 ? undefined : lineFor(index)}
                        aria-current={isCurrent ? 'step' : undefined}
                        className="relative flex min-w-0 items-center gap-3 sm:flex-1 sm:flex-col sm:gap-2"
                    >
                        {index > 0 ? (
                            <span
                                aria-hidden="true"
                                className={cn(
                                    'absolute bottom-1/2 left-[7px] h-[calc(100%+1rem)] w-0.5',
                                    'sm:top-[7px] sm:right-1/2 sm:bottom-auto sm:left-auto sm:h-0.5 sm:w-full',
                                    lineClass[lineFor(index)],
                                )}
                            />
                        ) : null}
                        <span
                            aria-hidden="true"
                            className={cn(
                                'relative z-10 size-4 rounded-full border-2',
                                stationClass[stage.status],
                            )}
                        />
                        <span
                            className={cn(
                                'text-[13px] sm:max-w-full sm:truncate',
                                ['pending', 'skipped'].includes(stage.status)
                                    ? 'text-muted-foreground'
                                    : 'text-foreground',
                                stage.status === 'failed' &&
                                    'font-medium text-halt',
                            )}
                        >
                            <span aria-hidden="true">{stage.label}</span>
                            <span className="sr-only">
                                {stage.label}: {stage.status}
                            </span>
                        </span>
                    </li>
                );
            })}
        </ol>
    );
}
