import { Link, router } from '@inertiajs/react';
import { AlertTriangle } from 'lucide-react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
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

export type DestroyServerTarget = {
    ulid: string;
    name: string;
    mode: string;
    provider?: string | null;
    region?: string | null;
    ipv4?: string | null;
    appsCount?: number;
    databasesCount?: number;
};

type Props = {
    server: DestroyServerTarget | null;
    /** Names and links for the apps on the server, when the page has them. */
    apps?: { ulid: string; name: string }[];
    onClose: () => void;
};

/**
 * Destroying (or disconnecting) a server needs its name typed exactly. A server
 * that still has apps can't be deleted at all, so the dialog says that up front
 * instead of letting someone type the name and then fail.
 */
export function DestroyServerDialog({ server, apps, onClose }: Props) {
    return (
        <Dialog
            open={server !== null}
            onOpenChange={(open) => !open && onClose()}
        >
            <DialogContent>
                {server ? (
                    // Keyed so the typed name and errors reset for each server.
                    <DestroyServerForm
                        key={server.ulid}
                        server={server}
                        apps={apps}
                        onClose={onClose}
                    />
                ) : null}
            </DialogContent>
        </Dialog>
    );
}

function DestroyServerForm({
    server,
    apps,
    onClose,
}: {
    server: DestroyServerTarget;
    apps?: { ulid: string; name: string }[];
    onClose: () => void;
}) {
    const [typed, setTyped] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [processing, setProcessing] = useState(false);

    const byo = server.mode === 'byo';
    const verb = byo ? 'Disconnect' : 'Destroy';
    const appCount = apps?.length ?? server.appsCount ?? 0;
    const blocked = appCount > 0;
    const matches = typed.trim() === server.name;

    const submit = (event: FormEvent) => {
        event.preventDefault();
        if (blocked || !matches || processing) {
            return;
        }
        router.cancelAll({ async: true, prefetch: false, sync: false });
        router.delete(`/servers/${server.ulid}`, {
            data: { confirm_name: typed },
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onFinish: () => setProcessing(false),
            onError: (errs) => setErrors(errs),
            onSuccess: () => onClose(),
        });
    };

    return (
        <>
            <DialogHeader>
                <DialogTitle>
                    {verb} server {server.name}
                </DialogTitle>
                <DialogDescription>
                    {byo
                        ? 'Upentra stops managing this server and removes its agent and SSH access. Nothing on the machine is deleted.'
                        : `This permanently destroys the server and all its data${server.provider ? ` at ${server.provider}` : ''}. This can't be undone.`}
                </DialogDescription>
            </DialogHeader>

            {blocked ? (
                <>
                    <Alert variant="destructive">
                        <AlertTriangle className="size-4" />
                        <AlertTitle>
                            This server still has {appCount}{' '}
                            {appCount === 1 ? 'app' : 'apps'} installed
                        </AlertTitle>
                        <AlertDescription>
                            <p>
                                Remove{' '}
                                {appCount === 1 ? 'the app' : 'every app'}{' '}
                                first, then you can {verb.toLowerCase()} the
                                server. Deleting an app also removes its DNS
                                record.
                            </p>
                            {apps && apps.length > 0 ? (
                                <ul className="mt-2 list-disc space-y-1 pl-4">
                                    {apps.map((app) => (
                                        <li key={app.ulid}>
                                            <Link
                                                href={`/apps/${app.ulid}?tab=settings`}
                                                className="font-medium underline underline-offset-2"
                                            >
                                                {app.name}
                                            </Link>
                                        </li>
                                    ))}
                                </ul>
                            ) : null}
                        </AlertDescription>
                    </Alert>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onClose}
                        >
                            Close
                        </Button>
                    </DialogFooter>
                </>
            ) : (
                <form onSubmit={submit} className="flex flex-col gap-4">
                    {server.region || server.ipv4 || server.databasesCount ? (
                        <div className="grid grid-cols-2 gap-2 rounded-lg border bg-muted/40 p-3 text-xs">
                            <span className="text-muted-foreground">
                                Region
                            </span>
                            <span className="font-medium uppercase">
                                {server.region ?? 'Custom'}
                            </span>
                            <span className="text-muted-foreground">
                                IP Address
                            </span>
                            <span className="font-mono">
                                {server.ipv4 ?? '—'}
                            </span>
                            <span className="text-muted-foreground">
                                Databases
                            </span>
                            <span className="font-medium">
                                {server.databasesCount ?? 0}
                            </span>
                        </div>
                    ) : null}
                    <div className="grid gap-1.5">
                        <Label htmlFor="destroy-server-confirm">
                            Type{' '}
                            <span className="font-mono font-semibold">
                                {server.name}
                            </span>{' '}
                            to confirm
                        </Label>
                        <Input
                            id="destroy-server-confirm"
                            value={typed}
                            onChange={(e) => setTyped(e.target.value)}
                            placeholder={server.name}
                            autoComplete="off"
                            autoFocus
                        />
                        <InputError
                            message={errors.confirm_name ?? errors.server}
                        />
                    </div>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onClose}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="submit"
                            variant="destructive"
                            disabled={!matches || processing}
                        >
                            {processing
                                ? `${verb === 'Destroy' ? 'Destroying' : 'Disconnecting'}…`
                                : `${verb} Server`}
                        </Button>
                    </DialogFooter>
                </form>
            )}
        </>
    );
}
