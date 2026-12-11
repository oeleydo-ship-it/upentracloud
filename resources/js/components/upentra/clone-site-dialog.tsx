import { useForm } from '@inertiajs/react';
import { Copy, Globe, Server as ServerIcon, ShieldCheck } from 'lucide-react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

export type CloneServerOption = {
    ulid: string;
    name: string;
    ipv4: string | null;
    region: string | null;
};

export function CloneSiteDialog({
    open,
    onOpenChange,
    appUlid,
    appName,
    currentServerUlid,
    servers,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    appUlid: string;
    appName: string;
    currentServerUlid: string;
    servers: CloneServerOption[];
}) {
    const form = useForm({
        name: `${appName}-clone`.slice(0, 50),
        server: currentServerUlid || servers[0]?.ulid || '',
        domain: '',
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(`/apps/${appUlid}/clone`, {
            onSuccess: () => onOpenChange(false),
        });
    };

    const isCrossServer = form.data.server !== currentServerUlid;

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle className="flex items-center gap-2">
                        <Copy className="size-4 text-primary" />
                        Clone {appName}
                    </DialogTitle>
                    <DialogDescription>
                        Clone all site files, shared storage, and{' '}
                        <code className="font-mono">.env</code> configuration to
                        the current server or transfer to another server with
                        zero downtime.
                    </DialogDescription>
                </DialogHeader>

                <form onSubmit={submit} className="flex flex-col gap-4">
                    <div className="grid gap-1.5">
                        <Label htmlFor="clone-name">New site name</Label>
                        <Input
                            id="clone-name"
                            value={form.data.name}
                            onChange={(e) =>
                                form.setData(
                                    'name',
                                    e.target.value.toLowerCase(),
                                )
                            }
                            placeholder={`${appName}-staging`}
                            autoComplete="off"
                            spellCheck={false}
                            required
                        />
                        <InputError message={form.errors.name} />
                    </div>

                    <div className="grid gap-1.5">
                        <Label htmlFor="clone-server">Target server</Label>
                        <select
                            id="clone-server"
                            value={form.data.server}
                            onChange={(e) =>
                                form.setData('server', e.target.value)
                            }
                            className="h-9 rounded-md border border-input bg-background px-3 text-sm"
                            required
                        >
                            {servers.map((s) => (
                                <option key={s.ulid} value={s.ulid}>
                                    {s.name}
                                    {s.ulid === currentServerUlid
                                        ? ' (Current server)'
                                        : ''}
                                    {s.ipv4 ? ` · ${s.ipv4}` : ''}
                                </option>
                            ))}
                        </select>
                        <InputError message={form.errors.server} />
                    </div>

                    <div className="grid gap-1.5">
                        <Label htmlFor="clone-domain">
                            Custom domain (optional)
                        </Label>
                        <div className="relative">
                            <Globe className="pointer-events-none absolute top-2.5 left-3 size-4 text-muted-foreground" />
                            <Input
                                id="clone-domain"
                                value={form.data.domain}
                                onChange={(e) =>
                                    form.setData('domain', e.target.value)
                                }
                                placeholder="staging.example.com"
                                className="pl-9 font-mono text-sm"
                                autoComplete="off"
                                spellCheck={false}
                            />
                        </div>
                        <p className="text-xs text-muted-foreground">
                            Leave blank to auto-assign a free platform domain,
                            or enter another domain to bind immediately.
                        </p>
                        <InputError message={form.errors.domain} />
                    </div>

                    <div className="flex items-start gap-2.5 rounded-lg border bg-muted/40 p-3 text-xs text-muted-foreground">
                        <ShieldCheck className="mt-0.5 size-4 shrink-0 text-emerald-600 dark:text-emerald-400" />
                        <div className="space-y-1">
                            <p className="font-medium text-foreground">
                                {isCrossServer
                                    ? 'Cross-server zero-downtime transfer'
                                    : 'Same-server zero-downtime clone'}
                            </p>
                            <p>
                                <span className="font-medium text-foreground">
                                    {appName}
                                </span>{' '}
                                stays online throughout the clone. All files and{' '}
                                <code className="font-mono">.env</code> values
                                are copied, and you&apos;ll receive an in-app
                                and email notification once completed.
                            </p>
                        </div>
                    </div>

                    {servers.length === 0 ? (
                        <p className="flex items-center gap-1.5 text-xs text-destructive">
                            <ServerIcon className="size-3.5" />
                            No ready servers available.
                        </p>
                    ) : null}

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
                            disabled={
                                form.processing ||
                                !form.data.name.trim() ||
                                servers.length === 0
                            }
                        >
                            {form.processing ? 'Starting clone…' : 'Clone Site'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
