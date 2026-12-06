import { Link, usePage } from '@inertiajs/react';
import { AlertTriangle } from 'lucide-react';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

export type QuotaStatus = {
    plan: string;
    used: number;
    limit: number | null;
    reached: boolean;
    /** At least 80% used, not yet reached. */
    nearing?: boolean;
    message: string | null;
};

/** "1 of 2 custom domains used on Free", or "3 custom domains, unlimited on Business". */
export function QuotaUsage({
    quota,
    noun,
    className,
}: {
    quota?: QuotaStatus | null;
    noun: string;
    className?: string;
}) {
    if (!quota) {
        return null;
    }

    return (
        <p
            className={cn(
                'text-xs text-muted-foreground tabular-nums',
                quota.reached && 'text-halt',
                quota.nearing && 'text-caution',
                className,
            )}
        >
            {quota.limit === null
                ? `${quota.used} ${noun}, unlimited on ${quota.plan}`
                : `${quota.used} of ${quota.limit} ${noun} used on ${quota.plan}`}
        </p>
    );
}

/**
 * Banner for a plan quota: a caution note from 80%, a prominent one when the
 * limit is reached or the server refused something for the plan (`message`).
 */
export function PlanLimitAlert({
    message,
    quota,
    className,
}: {
    message?: string | null;
    quota?: QuotaStatus | null;
    className?: string;
}) {
    const { currentTeam } = usePage().props;
    const activeMessage = message || (quota?.reached ? quota.message : null);
    const nearing =
        !activeMessage && quota?.nearing === true && quota.limit !== null;

    if (!activeMessage && !nearing) {
        return null;
    }

    const billingHref = currentTeam?.ulid
        ? `/teams/${currentTeam.ulid}/billing`
        : '/billing';

    const title = nearing
        ? `Nearing your plan limit (${quota!.used}/${quota!.limit} on ${quota!.plan})`
        : quota?.reached && quota.limit !== null
          ? `Plan limit reached (${quota.used}/${quota.limit} on ${quota.plan})`
          : 'Not on your plan';

    return (
        <Alert
            variant={nearing ? 'default' : 'destructive'}
            className={cn(
                nearing
                    ? 'border-caution/50 bg-caution/10 text-foreground [&>svg]:text-caution'
                    : 'border-halt/50 bg-halt/10 text-foreground [&>svg]:text-halt',
                className,
            )}
        >
            <AlertTriangle className="size-4" />
            <AlertTitle
                className={cn(
                    'font-semibold',
                    nearing ? 'text-caution' : 'text-halt',
                )}
            >
                {title}
            </AlertTitle>
            <AlertDescription className="text-foreground/90">
                <p>
                    {nearing
                        ? 'When you reach the limit, adding more needs a bigger plan. Nothing you have is removed.'
                        : activeMessage}
                </p>
                <div className="mt-1.5">
                    <Button
                        asChild
                        size="sm"
                        variant="outline"
                        className={cn(
                            'h-7 bg-background/80 text-xs font-medium hover:bg-background',
                            nearing ? 'border-caution/40' : 'border-halt/40',
                        )}
                    >
                        <Link href={billingHref}>
                            {nearing ? 'See plans' : 'Upgrade plan'}
                        </Link>
                    </Button>
                </div>
            </AlertDescription>
        </Alert>
    );
}
