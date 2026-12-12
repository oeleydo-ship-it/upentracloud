import { Link, usePage } from "@inertiajs/react";
import { Sparkles } from "lucide-react";

function shortDate(iso: string): string {
    return new Date(iso).toLocaleDateString(undefined, {
        month: "long",
        day: "numeric",
    });
}

/** A running free trial of the current team, above every page. */
export function TrialBanner() {
    const { trialBanner: trial, currentTeam } = usePage().props;

    if (!trial) {
        return null;
    }

    const owner = currentTeam?.role === "owner";
    const left =
        trial.daysLeft <= 1 ? "ends today" : `ends in ${trial.daysLeft} days`;
    const message =
        trial.kind === "card"
            ? `Your ${trial.plan} trial ${left} (${shortDate(trial.endsAt)}). Your card is charged then unless you cancel.`
            : `Your ${trial.plan} trial ${left} (${shortDate(trial.endsAt)}). ${
                  owner
                      ? `Add a card to keep ${trial.plan}; otherwise the team moves to Free and keeps what it has.`
                      : "Ask a team owner to add a card to keep it."
              }`;

    return (
        <div
            role="status"
            className="flex flex-wrap items-center gap-x-3 gap-y-1 border-b bg-primary/5 px-4 py-2 text-sm"
        >
            <Sparkles className="size-4 shrink-0 text-primary" />
            <span className="min-w-0 flex-1">{message}</span>
            {owner ? (
                <Link
                    href={trial.billingUrl}
                    className="font-medium text-primary hover:underline"
                >
                    {trial.kind === "card" ? "Manage billing" : "Add a card"}
                </Link>
            ) : null}
        </div>
    );
}
