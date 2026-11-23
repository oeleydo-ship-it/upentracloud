import { Button } from '@/components/ui/button';

/** Shown when saved changes couldn't be pushed to the server. Retry pushes them all again. */
export function OutOfSync({
    what,
    onRetry,
    canRetry,
}: {
    what: string;
    onRetry: () => void;
    canRetry: boolean;
}) {
    return (
        <div
            role="alert"
            className="flex flex-wrap items-center gap-3 rounded-lg border border-caution/50 bg-caution/10 p-4"
        >
            <p className="flex-1">
                <span className="font-medium">Not on the server yet.</span> Your{' '}
                {what} are saved, but the last update didn't reach the server.
            </p>
            {canRetry ? (
                <Button size="sm" variant="outline" onClick={onRetry}>
                    Retry
                </Button>
            ) : null}
        </div>
    );
}
