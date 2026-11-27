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
    message: string | null;
};

/** Prominent banner when a team hits its plan quota or fails plan validation. */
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

    if (!activeMessage) {
        return null;
    }

    const billingHref = currentTeam?.ulid
        ? `/teams/${currentTeam.ulid}/billing`
        : '/billing';

    const title =
        quota?.reached && quota.limit !== null
            ? `Plan limit reached (${quota.used}/${quota.limit} on ${quota.plan})`
            : 'Plan limit reached';

    return (
        <Alert
            variant="destructive"
            className={cn(
                'border-halt/50 bg-halt/10 text-foreground [&>svg]:text-halt',
                className,
            )}
        >
            <AlertTriangle className="size-4" />
            <AlertTitle className="font-semibold text-halt">{title}</AlertTitle>
            <AlertDescription className="text-foreground/90">
                <p>{activeMessage}</p>
                <div className="mt-1.5">
                    <Button
                        asChild
                        size="sm"
                        variant="outline"
                        className="h-7 border-halt/40 bg-background/80 text-xs font-medium hover:bg-background"
                    >
                        <Link href={billingHref}>Upgrade plan</Link>
                    </Button>
                </div>
            </AlertDescription>
        </Alert>
    );
}
