import { ExternalLink } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';
import { toast } from 'sonner';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { jsonRequest, postJson } from '@/lib/json-request';
import type { CatalogPlugin, SecurityAction } from './types';
import { securityUrl } from './types';

type Verb = 'install' | 'activate' | 'deactivate' | 'update';

const VERB_LABELS: Record<Verb, string> = {
    install: 'Install',
    activate: 'Activate',
    deactivate: 'Deactivate',
    update: 'Update',
};

/** The security plugin catalog with install, activate, deactivate and update. */
export function SecurityPluginsPanel({
    appUlid,
    canManage,
    ready,
    runningAction,
    refreshKey,
    onStarted,
}: {
    appUlid: string;
    canManage: boolean;
    ready: boolean;
    runningAction: SecurityAction | null;
    refreshKey: number;
    onStarted: () => void;
}) {
    const [plugins, setPlugins] = useState<CatalogPlugin[] | null>(null);
    const [confirm, setConfirm] = useState<{
        plugin: CatalogPlugin;
        verb: Verb;
        conflicts?: string[];
        message?: string;
    } | null>(null);
    const [sending, setSending] = useState(false);

    const load = useCallback(() => {
        jsonRequest<{ plugins: CatalogPlugin[] }>(
            'GET',
            securityUrl(appUlid, '/plugins'),
        )
            .then((r) => setPlugins(r.plugins))
            .catch((e: Error) => toast.error(e.message));
    }, [appUlid]);

    useEffect(load, [load, refreshKey]);

    const send = async (
        plugin: CatalogPlugin,
        verb: Verb,
        confirmConflicts = false,
    ) => {
        setSending(true);
        const { ok, data } = await postJson<{
            error?: string;
            message?: string;
            conflicts?: string[];
            errors?: Record<string, string[]>;
        }>(securityUrl(appUlid, `/plugins/${plugin.slug}/${verb}`), {
            confirm_conflicts: confirmConflicts,
        }).catch(() => ({
            ok: false,
            data: {} as {
                error?: string;
                message?: string;
                conflicts?: string[];
                errors?: Record<string, string[]>;
            },
        }));
        setSending(false);

        if (!ok && data.conflicts) {
            setConfirm({
                plugin,
                verb,
                conflicts: data.conflicts,
                message: data.error,
            });

            return;
        }
        if (!ok) {
            toast.error(
                data.error ??
                    (data.errors ? Object.values(data.errors)[0]?.[0] : null) ??
                    data.message ??
                    'The change could not be started.',
            );

            return;
        }

        setConfirm(null);
        toast.success(`${VERB_LABELS[verb]} started for ${plugin.name}.`);
        onStarted();
    };

    const busy = runningAction !== null || sending;

    return (
        <div className="flex flex-col gap-4">
            {runningAction ? (
                <p
                    role="status"
                    className="rounded-md border bg-muted/40 p-3 text-sm"
                >
                    Working on {runningAction.target}… other changes wait until
                    it finishes.
                </p>
            ) : null}
            {!ready ? (
                <p className="text-sm text-muted-foreground">
                    Plugin changes are available once WordPress is ready.
                </p>
            ) : null}
            {plugins === null ? (
                <p className="text-sm text-muted-foreground">Loading…</p>
            ) : (
                <ul className="grid gap-3 md:grid-cols-2">
                    {plugins.map((p) => (
                        <li
                            key={p.slug}
                            className="flex flex-col gap-3 rounded-lg border p-4"
                        >
                            <div className="flex items-start justify-between gap-2">
                                <div>
                                    <p className="font-medium">{p.name}</p>
                                    <p className="text-xs text-muted-foreground">
                                        by {p.developer}
                                    </p>
                                </div>
                                <Badge
                                    variant={
                                        p.status === 'active'
                                            ? 'default'
                                            : 'outline'
                                    }
                                >
                                    {p.status === 'active'
                                        ? 'Active'
                                        : p.status === 'inactive'
                                          ? 'Installed, inactive'
                                          : 'Not installed'}
                                </Badge>
                            </div>
                            <p className="text-sm">{p.description}</p>
                            <ul className="flex flex-wrap gap-1">
                                {p.features.map((f) => (
                                    <li key={f}>
                                        <Badge variant="secondary">{f}</Badge>
                                    </li>
                                ))}
                            </ul>
                            <p className="text-xs text-muted-foreground">
                                {p.installedVersion
                                    ? `Installed ${p.installedVersion}`
                                    : 'Not installed'}
                                {p.availableVersion
                                    ? ` · Latest ${p.availableVersion}`
                                    : ''}
                            </p>
                            <div className="mt-auto flex flex-wrap gap-2">
                                {canManage ? (
                                    <PluginButtons
                                        plugin={p}
                                        disabled={busy || !ready}
                                        onAct={(verb) =>
                                            verb === 'activate' ||
                                            verb === 'install'
                                                ? send(p, verb)
                                                : setConfirm({
                                                      plugin: p,
                                                      verb,
                                                  })
                                        }
                                    />
                                ) : null}
                                {p.settingsUrl ? (
                                    <Button size="sm" variant="ghost" asChild>
                                        <a
                                            href={p.settingsUrl}
                                            target="_blank"
                                            rel="noreferrer"
                                        >
                                            Settings{' '}
                                            <ExternalLink className="size-3" />
                                        </a>
                                    </Button>
                                ) : null}
                            </div>
                        </li>
                    ))}
                </ul>
            )}

            <Dialog
                open={confirm !== null}
                onOpenChange={(o) => !o && setConfirm(null)}
            >
                <DialogContent>
                    {confirm ? (
                        <>
                            <DialogHeader>
                                <DialogTitle>
                                    {VERB_LABELS[confirm.verb]}{' '}
                                    {confirm.plugin.name}?
                                </DialogTitle>
                                <DialogDescription>
                                    {confirm.message ??
                                        (confirm.verb === 'deactivate'
                                            ? `${confirm.plugin.name} stops protecting the site until it's activated again.`
                                            : `WordPress updates ${confirm.plugin.name} to the latest version. Take a backup first if the site is busy.`)}
                                </DialogDescription>
                            </DialogHeader>
                            <DialogFooter>
                                <Button
                                    variant="outline"
                                    onClick={() => setConfirm(null)}
                                >
                                    Cancel
                                </Button>
                                <Button
                                    variant={
                                        confirm.conflicts
                                            ? 'destructive'
                                            : 'default'
                                    }
                                    disabled={sending}
                                    onClick={() =>
                                        send(
                                            confirm.plugin,
                                            confirm.verb,
                                            confirm.conflicts !== undefined,
                                        )
                                    }
                                >
                                    {confirm.conflicts
                                        ? 'Activate anyway'
                                        : VERB_LABELS[confirm.verb]}
                                </Button>
                            </DialogFooter>
                        </>
                    ) : null}
                </DialogContent>
            </Dialog>
        </div>
    );
}

function PluginButtons({
    plugin: p,
    disabled,
    onAct,
}: {
    plugin: CatalogPlugin;
    disabled: boolean;
    onAct: (verb: Verb) => void;
}) {
    if (p.status === 'not_installed') {
        return (
            <Button
                size="sm"
                disabled={disabled}
                onClick={() => onAct('install')}
            >
                Install
            </Button>
        );
    }

    return (
        <>
            {p.status === 'active' ? (
                <Button
                    size="sm"
                    variant="outline"
                    disabled={disabled}
                    onClick={() => onAct('deactivate')}
                >
                    Deactivate
                </Button>
            ) : (
                <Button
                    size="sm"
                    disabled={disabled}
                    onClick={() => onAct('activate')}
                >
                    Activate
                </Button>
            )}
            {p.updateVersion ? (
                <Button
                    size="sm"
                    variant="outline"
                    disabled={disabled}
                    onClick={() => onAct('update')}
                >
                    Update to {p.updateVersion}
                </Button>
            ) : null}
        </>
    );
}
