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
 * a broken connector. When `onSelect` is passed, each station is directly
 * clickable to switch the output log below without duplicating the stage row.
 */
export function DeploymentTrack({
    stages,
    selectedKey,
    onSelect,
    className,
}: {
    stages: Stage[];
    selectedKey?: string;
    onSelect?: (key: string) => void;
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
                const isSelected = selectedKey === stage.key;

                const content = (
                    <>
                        <span
                            aria-hidden="true"
                            className={cn(
                                'relative z-10 size-4 shrink-0 rounded-full border-2 transition-shadow',
                                stationClass[stage.status],
                                isSelected && 'ring-2 ring-primary/30 ring-offset-2 ring-offset-card',
                            )}
                        />
                        <span
                            className={cn(
                                'text-[13px] sm:max-w-full sm:truncate',
                                ['pending', 'skipped'].includes(stage.status)
                                    ? 'text-muted-foreground'
                                    : 'text-foreground',
                                isSelected && 'font-semibold text-foreground underline decoration-primary decoration-2 underline-offset-4',
                                stage.status === 'failed' &&
                                    'font-medium text-halt',
                            )}
                        >
                            <span aria-hidden="true">{stage.label}</span>
                            <span className="sr-only">
                                {stage.label}: {stage.status}
                            </span>
                        </span>
                    </>
                );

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
                        {onSelect ? (
                            <button
                                type="button"
                                aria-pressed={isSelected}
                                onClick={() => onSelect(stage.key)}
                                className="relative z-10 flex min-w-0 cursor-pointer items-center gap-3 rounded-md focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none sm:flex-col sm:gap-2"
                            >
                                {content}
                            </button>
                        ) : (
                            content
                        )}
                    </li>
                );
            })}
        </ol>
    );
}
