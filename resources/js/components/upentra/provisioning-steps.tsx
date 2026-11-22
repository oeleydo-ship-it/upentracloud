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
}: {
    steps: ProvisioningStep[];
    canRetry: boolean;
    onRetry: () => void;
}) {
    return (
        <ol aria-label="Setup progress" className="flex flex-col">
            {steps.map((step, index) => (
                <li
                    key={step.key}
                    data-state={step.state}
                    aria-current={step.state === 'running' ? 'step' : undefined}
                    className="relative flex gap-3 pb-5 last:pb-0"
                >
                    {index < steps.length - 1 ? (
                        <span
                            aria-hidden="true"
                            className={cn(
                                'absolute top-4 left-[7px] h-full w-0.5',
                                step.state === 'done' ? 'bg-live' : 'bg-border',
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
                                step.state === 'pending' &&
                                    'text-muted-foreground',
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
                            <div>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={onRetry}
                                >
                                    Retry from this step
                                </Button>
                            </div>
                        ) : null}
                    </div>
                </li>
            ))}
        </ol>
    );
}
