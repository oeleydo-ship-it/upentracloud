import { router } from "@inertiajs/react";
import { ChevronDown, LogOut, RefreshCw, UserRoundCog } from "lucide-react";
import { useState } from "react";
import { Button } from "@/components/ui/button";
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from "@/components/ui/dialog";
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";

/** The GitHub OAuth start URL. A full page visit: GitHub's pages can't load inside an Inertia request. */
export function gitHubConnectUrl(next?: string, switchAccount = false): string {
    const params = new URLSearchParams();

    if (next) {
        params.set("next", next);
    }

    if (switchAccount) {
        params.set("switch", "1");
    }

    const query = params.toString();

    return `/auth/github${query ? `?${query}` : ""}`;
}

/**
 * Confirms disconnecting GitHub and says what happens to existing apps.
 * With switchAccount, it sends the user to GitHub's account chooser afterwards.
 */
export function GitHubDisconnectDialog({
    open,
    onOpenChange,
    username,
    next,
    switchAccount = false,
    appCount,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    username: string;
    next?: string;
    switchAccount?: boolean;
    appCount?: number;
}) {
    const [processing, setProcessing] = useState(false);

    const disconnect = () => {
        router.delete("/settings/github", {
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onFinish: () => setProcessing(false),
            onSuccess: () => {
                onOpenChange(false);

                if (switchAccount) {
                    window.location.href = gitHubConnectUrl(next, true);
                }
            },
        });
    };

    const apps =
        appCount === undefined
            ? "Apps that already deploy from GitHub"
            : appCount === 1
              ? "The 1 app in this team that deploys from GitHub"
              : `The ${appCount} apps in this team that deploy from GitHub`;

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>
                        {switchAccount
                            ? "Switch GitHub account?"
                            : `Disconnect GitHub (@${username})?`}
                    </DialogTitle>
                    <DialogDescription>
                        Upentra forgets the connection and revokes its access at
                        GitHub.
                    </DialogDescription>
                </DialogHeader>

                <ul className="list-disc space-y-2 pl-5 text-sm text-muted-foreground">
                    {appCount === 0 ? null : (
                        <li>
                            {apps} keep deploying on push. Each one has its own
                            deploy key and webhook on its repository, and those
                            stay in place.
                        </li>
                    )}
                    <li>
                        Deleting one of those apps while GitHub is disconnected
                        won&apos;t remove its deploy key and webhook from
                        GitHub. Remove them in the repository&apos;s settings
                        afterwards.
                    </li>
                    <li>
                        Picking repositories for new apps needs GitHub connected
                        again
                        {switchAccount
                            ? ". You choose the account next."
                            : ". You can connect any GitHub account."}
                    </li>
                </ul>

                <DialogFooter>
                    <DialogClose asChild>
                        <Button variant="outline" disabled={processing}>
                            Cancel
                        </Button>
                    </DialogClose>
                    <Button
                        variant="destructive"
                        onClick={disconnect}
                        disabled={processing}
                    >
                        {switchAccount
                            ? "Disconnect and choose account"
                            : "Disconnect GitHub"}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/** "Manage" menu for a connected GitHub account: reconnect, switch account, disconnect. */
export function GitHubConnectionMenu({
    username,
    next,
    appCount,
}: {
    username: string;
    next?: string;
    appCount?: number;
}) {
    const [dialog, setDialog] = useState<"disconnect" | "switch" | null>(null);

    return (
        <>
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        aria-label={`Manage GitHub connection @${username}`}
                    >
                        Manage
                        <ChevronDown aria-hidden />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                    <DropdownMenuItem asChild>
                        <a href={gitHubConnectUrl(next)}>
                            <RefreshCw aria-hidden />
                            Reconnect GitHub
                        </a>
                    </DropdownMenuItem>
                    <DropdownMenuItem onSelect={() => setDialog("switch")}>
                        <UserRoundCog aria-hidden />
                        Use a different account
                    </DropdownMenuItem>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem
                        variant="destructive"
                        onSelect={() => setDialog("disconnect")}
                    >
                        <LogOut aria-hidden />
                        Disconnect
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>

            <GitHubDisconnectDialog
                open={dialog !== null}
                onOpenChange={(open) => !open && setDialog(null)}
                username={username}
                next={next}
                switchAccount={dialog === "switch"}
                appCount={appCount}
            />
        </>
    );
}
