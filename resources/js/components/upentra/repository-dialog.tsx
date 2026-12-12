import { useForm } from "@inertiajs/react";
import { GitBranch, KeyRound } from "lucide-react";
import type { FormEvent } from "react";
import { useEffect } from "react";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Checkbox } from "@/components/ui/checkbox";
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";

/**
 * Change the repository address, branch and access token the next deploy clones.
 * The token is write-only: the page only knows whether one is saved.
 */
export function RepositoryDialog({
    app,
    open,
    onOpenChange,
}: {
    app: {
        ulid: string;
        repositoryUrl: string | null;
        branch: string;
        hasRepositoryToken: boolean;
        repositoryProvider: string;
    };
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const form = useForm({
        repository_url: app.repositoryUrl ?? "",
        branch: app.branch,
        repository_token: "",
        clear_token: false,
    });

    const isSsh =
        form.data.repository_url.trim() !== "" &&
        !form.data.repository_url.trim().startsWith("https://");

    // Start from the saved values each time it opens (they change after a save).
    useEffect(() => {
        if (!open) {
            return;
        }
        form.setDefaults({
            repository_url: app.repositoryUrl ?? "",
            branch: app.branch,
            repository_token: "",
            clear_token: false,
        });
        form.reset();
        form.clearErrors();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.put(`/apps/${app.ulid}/repository`, {
            preserveScroll: true,
            onSuccess: () => {
                form.setData("repository_token", "");
                onOpenChange(false);
            },
            onError: () => form.setData("repository_token", ""),
        });
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle className="flex items-center gap-2">
                        <GitBranch className="size-4 text-primary" />
                        Change repository
                    </DialogTitle>
                    <DialogDescription>
                        The next deploy clones this branch from this address.
                        The running release stays live until then.
                    </DialogDescription>
                </DialogHeader>

                <form
                    id="repository-form"
                    onSubmit={submit}
                    className="grid gap-4"
                >
                    <div className="grid gap-2">
                        <Label htmlFor="repository-url">Repository URL</Label>
                        <Input
                            id="repository-url"
                            value={form.data.repository_url}
                            onChange={(e) =>
                                form.setData("repository_url", e.target.value)
                            }
                            placeholder="https://github.com/acme/shop.git"
                            className="font-mono text-sm"
                            spellCheck={false}
                            autoComplete="off"
                            required
                        />
                        <p className="text-xs text-muted-foreground">
                            An https:// address, or a git@ address that clones
                            with the app's deploy key.
                        </p>
                        <InputError message={form.errors.repository_url} />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="repository-branch">Branch</Label>
                        <Input
                            id="repository-branch"
                            value={form.data.branch}
                            onChange={(e) =>
                                form.setData("branch", e.target.value)
                            }
                            placeholder="main"
                            className="font-mono text-sm"
                            spellCheck={false}
                            autoComplete="off"
                            required
                        />
                        <InputError message={form.errors.branch} />
                    </div>

                    <div className="grid gap-2">
                        <div className="flex items-center justify-between gap-2">
                            <Label htmlFor="repository-token">
                                Access token (private repositories)
                            </Label>
                            {app.hasRepositoryToken &&
                            !form.data.clear_token ? (
                                <span className="inline-flex items-center gap-1 rounded-full bg-primary/10 px-2 py-0.5 text-xs font-medium text-primary">
                                    <KeyRound className="size-3" />
                                    Token saved
                                </span>
                            ) : null}
                        </div>
                        <Input
                            id="repository-token"
                            type="password"
                            value={form.data.repository_token}
                            onChange={(e) =>
                                form.setData("repository_token", e.target.value)
                            }
                            placeholder={
                                isSsh
                                    ? "Not used with git@ addresses"
                                    : app.hasRepositoryToken
                                      ? "Leave blank to keep the saved token"
                                      : "ghp_… or glpat-…"
                            }
                            disabled={isSsh || form.data.clear_token}
                            className="font-mono text-sm"
                            spellCheck={false}
                            autoComplete="new-password"
                        />
                        <p className="text-xs text-muted-foreground">
                            {isSsh
                                ? "git@ addresses clone with the deploy key from Settings. A saved token is removed."
                                : "A personal access token with read access to the repository (GitHub, GitLab or Bitbucket). Stored encrypted and never shown again; deploy logs mask it."}
                        </p>
                        <InputError message={form.errors.repository_token} />
                        {app.hasRepositoryToken && !isSsh ? (
                            <div className="flex items-center gap-2">
                                <Checkbox
                                    id="repository-clear-token"
                                    checked={form.data.clear_token}
                                    onCheckedChange={(checked) => {
                                        form.setData((data) => ({
                                            ...data,
                                            clear_token: checked === true,
                                            repository_token: "",
                                        }));
                                    }}
                                />
                                <Label
                                    htmlFor="repository-clear-token"
                                    className="text-sm font-normal"
                                >
                                    Remove the saved token
                                </Label>
                            </div>
                        ) : null}
                    </div>

                    {app.repositoryProvider === "github" ? (
                        <p className="rounded-md border bg-muted/40 p-3 text-xs text-muted-foreground">
                            This app is linked to its GitHub repository. Point
                            it at another repository and Upentra moves the
                            deploy key and push webhook to it through your
                            GitHub connection when it can.
                        </p>
                    ) : null}
                </form>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => onOpenChange(false)}
                    >
                        Cancel
                    </Button>
                    <Button
                        type="submit"
                        form="repository-form"
                        disabled={form.processing}
                    >
                        {form.processing ? "Saving…" : "Save repository"}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
