import { useEffect, useRef, useState } from 'react';
import { DeploymentTrack } from '@/components/upentra/deployment-track';
import { cn } from '@/lib/utils';
import { STAGE_LABELS } from '@/types/apps';
import type { DeploymentStageRow, StageName } from '@/types/apps';

/** The stage worth looking at: the one that failed, else the one running, else the last that ran. */
function focusStage(stages: DeploymentStageRow[]): StageName {
    const failed = stages.find((s) => s.status === 'failed');
    const running = stages.find((s) => s.status === 'running');
    const ran = [...stages].reverse().find((s) => s.status === 'done');

    return (failed ?? running ?? ran ?? stages[0]).stage;
}

/**
 * A deployment's track with each station's output underneath. Follows the live stage
 * until the reader picks a station; the log sticks to the bottom unless scrolled up.
 */
export function DeploymentLog({
    stages,
    live,
}: {
    stages: DeploymentStageRow[];
    /** Output received over the websocket since `stages` was loaded, by stage. */
    live: Partial<Record<StageName, string>>;
}) {
    const [picked, setPicked] = useState<StageName | null>(null);
    const selected = picked ?? focusStage(stages);
    const row = stages.find((s) => s.stage === selected) ?? stages[0];
    const output = row.output + (live[row.stage] ?? '');
    const label = STAGE_LABELS[row.stage];

    const scroller = useRef<HTMLDivElement>(null);
    const pinned = useRef(true);
    useEffect(() => {
        const el = scroller.current;
        if (el && pinned.current) {
            el.scrollTop = el.scrollHeight;
        }
    }, [output, selected]);

    return (
        <div className="flex flex-col gap-4">
            <DeploymentTrack
                stages={stages.map((s) => ({
                    key: s.stage,
                    label: STAGE_LABELS[s.stage],
                    status: s.status,
                }))}
            />
            <div
                role="group"
                aria-label="Show the output of"
                className="flex flex-wrap gap-1"
            >
                {stages.map((s) => (
                    <button
                        key={s.stage}
                        type="button"
                        aria-pressed={s.stage === selected}
                        onClick={() => {
                            pinned.current = true;
                            setPicked(s.stage);
                        }}
                        className={cn(
                            'rounded-md px-2.5 py-1 text-[13px] transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                            s.stage === selected
                                ? 'bg-foreground text-background'
                                : 'text-muted-foreground hover:bg-accent hover:text-foreground',
                            s.status === 'failed' &&
                                s.stage !== selected &&
                                'text-halt',
                        )}
                    >
                        {STAGE_LABELS[s.stage]}
                    </button>
                ))}
            </div>
            <section
                aria-label={`${label} output`}
                className="overflow-hidden rounded-lg border bg-graphite text-[#d9dfe4]"
            >
                <div
                    ref={scroller}
                    onScroll={(event) => {
                        const el = event.currentTarget;
                        pinned.current =
                            el.scrollHeight - el.scrollTop - el.clientHeight <
                            24;
                    }}
                    className="max-h-[28rem] min-h-40 overflow-y-auto p-4"
                >
                    {row.status === 'skipped' ? (
                        <p className="font-mono text-xs text-[#9aa5b1]">
                            Nothing to do for this app, so this step was
                            skipped.
                        </p>
                    ) : output === '' ? (
                        <p className="font-mono text-xs text-[#9aa5b1]">
                            {row.status === 'running'
                                ? 'Waiting for output…'
                                : row.status === 'pending'
                                  ? "This step hasn't started."
                                  : 'No output.'}
                        </p>
                    ) : (
                        <pre className="font-mono text-xs leading-relaxed break-words whitespace-pre-wrap">
                            {output}
                        </pre>
                    )}
                </div>
            </section>
        </div>
    );
}
