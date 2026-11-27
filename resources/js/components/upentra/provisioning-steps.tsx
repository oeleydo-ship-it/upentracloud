import { RotateCcw } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

export type StepState = 'pending' | 'running' | 'done' | 'failed';

export type ProvisioningStep = { key: string; label: string; state: StepState };

const dotClass: Record<StepState, string> = {
    done: 'border-live bg-live',
    running: 'border-caution bg-card motion-safe:animate-track-pulse',
    pending: 'border-border bg-card',
    failed: 'border-halt bg-halt',
};

/** Vertical version of the deployment track, for server setup. */
export function ProvisioningSteps({
    steps,
    canRetry,
    onRetry,
    canRecreate = false,
    onRecreate,
}: {
    steps: ProvisioningStep[];
    canRetry: boolean;
    onRetry: () => void;
    canRecreate?: boolean;
    onRecreate?: () => void;
}) {
    const doneCount = steps.filter((s) => s.state === 'done').length;
    const total = steps.length;
    const pct = total > 0 ? Math.round((doneCount / total) * 100) : 0;

    return (
        <div className="flex flex-col gap-4 rounded-lg border bg-card p-4">
            <div className="flex flex-col gap-1.5">
                <div className="flex items-center justify-between text-xs text-muted-foreground">
                    <span>
                        {doneCount} of {total} steps completed
                    </span>
                    <span className="font-mono tabular-nums">{pct}%</span>
                </div>
                <div className="h-1.5 w-full overflow-hidden rounded-full bg-muted">
                    <div
                        className="h-full bg-live transition-all duration-300"
                        style={{ width: `${pct}%` }}
                    />
                </div>
            </div>

            <ol aria-label="Setup progress" className="flex flex-col">
                {steps.map((step, index) => (
                    <li
                        key={step.key}
                        data-state={step.state}
                        aria-current={
                            step.state === 'running' ? 'step' : undefined
                        }
                        className="relative flex gap-3 pb-5 last:pb-0"
                    >
                        {index < steps.length - 1 ? (
                            <span
                                aria-hidden="true"
                                className={cn(
                                    'absolute top-4 left-[7px] h-full w-0.5',
                                    step.state === 'done'
                                        ? 'bg-live'
                                        : 'bg-border',
                                )}
                            />
                        ) : null}
                        <span
                            aria-hidden="true"
                            className={cn(
                                'relative z-10 mt-0.5 size-4 shrink-0 rounded-full border-2',
                                dotClass[step.state],
                            )}
                        />
                        <div className="flex min-w-0 flex-col gap-2">
                            <span
                                className={cn(
                                    'text-sm',
                                    step.state === 'pending' &&
                                        'text-muted-foreground',
                                    step.state === 'running' && 'font-medium',
                                    step.state === 'failed' &&
                                        'font-medium text-halt',
                                )}
                            >
                                <span aria-hidden="true">{step.label}</span>
                                <span className="sr-only">
                                    {step.label}: {step.state}
                                </span>
                            </span>
                            {step.state === 'failed' && canRetry ? (
                                <div className="flex flex-wrap gap-2">
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={onRetry}
                                    >
                                        Retry from this step
                                    </Button>
                                    {canRecreate && onRecreate ? (
                                        <Button
                                            size="sm"
                                            variant="secondary"
                                            onClick={onRecreate}
                                        >
                                            <RotateCcw className="mr-1.5 size-3.5" />
                                            Recreate VM
                                        </Button>
                                    ) : null}
                                </div>
                            ) : null}
                        </div>
                    </li>
                ))}
            </ol>
        </div>
    );
}
