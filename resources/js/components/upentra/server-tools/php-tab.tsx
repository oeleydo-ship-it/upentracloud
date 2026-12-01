import { type FormEvent, useCallback, useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { jsonRequest } from '@/lib/json-request';

type PhpState = {
    installed: boolean;
    version: string | null;
    extensions: string[];
    settings: Record<string, string>;
    override: Record<string, string>;
};

const HELP: Record<string, string> = {
    memory_limit: 'e.g. 256M, 1G or -1',
    upload_max_filesize: 'e.g. 64M',
    post_max_size: 'e.g. 64M (at least the upload size)',
    max_execution_time: 'seconds, 0 = no limit',
    max_input_time: 'seconds, -1 = same as execution',
    max_input_vars: 'e.g. 3000',
};

export function PhpTab({
    serverUlid,
    settingKeys,
    allowedExtensions,
    canManage,
}: {
    serverUlid: string;
    settingKeys: string[];
    allowedExtensions: string[];
    canManage: boolean;
}) {
    const base = `/servers/${serverUlid}/tools/php`;
    const [state, setState] = useState<PhpState | null>(null);
    const [form, setForm] = useState<Record<string, string>>({});
    const [error, setError] = useState<string | null>(null);
    const [notice, setNotice] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);

    const load = useCallback(() => {
        setError(null);
        jsonRequest<PhpState>('GET', base)
            .then((s) => {
                setState(s);
                setForm(
                    Object.fromEntries(
                        settingKeys.map((k) => [k, s.override[k] ?? '']),
                    ),
                );
            })
            .catch((e: Error) => setError(e.message));
    }, [base, settingKeys]);

    useEffect(() => load(), [load]);

    const save = (e: FormEvent) => {
        e.preventDefault();
        setBusy(true);
        setError(null);
        setNotice(null);
        jsonRequest('PUT', `${base}/settings`, form)
            .then(() => {
                setNotice('Saved. PHP-FPM accepted the settings and reloaded.');
                load();
            })
            .catch((err: Error) => setError(err.message))
            .finally(() => setBusy(false));
    };

    const install = (ext: string) => {
        if (
            !window.confirm(
                `Install php8.4-${ext} with apt and reload PHP-FPM?`,
            )
        ) {
            return;
        }
        setError(null);
        jsonRequest('POST', `${base}/extensions`, { extension: ext })
            .then(() =>
                setNotice(
                    `Installing ${ext} in the background. Follow it in the server's task list, then refresh.`,
                ),
            )
            .catch((err: Error) => setError(err.message));
    };

    if (state && !state.installed) {
        return (
            <p className="text-sm text-muted-foreground">
                PHP 8.4 is not installed on this server.
            </p>
        );
    }

    return (
        <div className="flex flex-col gap-5">
            {error ? (
                <p
                    role="alert"
                    className="rounded-md border border-destructive/30 bg-destructive/5 p-3 text-sm text-destructive"
                >
                    {error}
                </p>
            ) : null}
            {notice ? (
                <p
                    role="status"
                    className="rounded-md border border-emerald-500/30 bg-emerald-500/5 p-3 text-sm text-emerald-700 dark:text-emerald-400"
                >
                    {notice}
                </p>
            ) : null}

            <section className="rounded-xl border bg-card p-5 shadow-2xs">
                <h2 className="text-base font-semibold">
                    PHP {state?.version ?? '…'}{' '}
                    <span className="text-sm font-normal text-muted-foreground">
                        (FPM)
                    </span>
                </h2>
                <form
                    onSubmit={save}
                    className="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3"
                >
                    {settingKeys.map((k) => (
                        <label
                            key={k}
                            className="flex flex-col gap-1 text-xs text-muted-foreground"
                        >
                            <span className="font-mono text-foreground">
                                {k}
                            </span>
                            <Input
                                value={form[k] ?? ''}
                                onChange={(e) =>
                                    setForm({ ...form, [k]: e.target.value })
                                }
                                placeholder={
                                    state?.settings[k]
                                        ? `now ${state.settings[k]}`
                                        : HELP[k]
                                }
                                disabled={!canManage}
                                className="h-9 font-mono"
                            />
                            <span>
                                Effective:{' '}
                                <span className="font-mono">
                                    {state?.settings[k] ?? '…'}
                                </span>{' '}
                                · {HELP[k]}
                            </span>
                        </label>
                    ))}
                    {canManage ? (
                        <div className="flex items-end sm:col-span-2 lg:col-span-3">
                            <Button type="submit" disabled={busy || !state}>
                                {busy ? 'Saving…' : 'Save and reload PHP-FPM'}
                            </Button>
                            <span className="ml-3 text-xs text-muted-foreground">
                                Empty fields fall back to PHP&apos;s defaults.
                                Saved to 99-upentra.ini; a config that PHP-FPM
                                rejects is rolled back.
                            </span>
                        </div>
                    ) : null}
                </form>
            </section>

            <section className="rounded-xl border bg-card p-5 shadow-2xs">
                <h2 className="text-base font-semibold">Extensions</h2>
                <p className="mt-1 text-xs text-muted-foreground">
                    Loaded: {state ? state.extensions.join(', ') : '…'}
                </p>
                {canManage ? (
                    <div className="mt-4 flex flex-wrap gap-2">
                        {allowedExtensions.map((ext) => {
                            const loaded =
                                state?.extensions.includes(
                                    ext === 'mysql' ? 'mysqli' : ext,
                                ) ?? false;
                            return (
                                <Button
                                    key={ext}
                                    size="sm"
                                    variant="outline"
                                    disabled={loaded || !state}
                                    onClick={() => install(ext)}
                                    title={
                                        loaded
                                            ? 'Already loaded'
                                            : `Install php8.4-${ext}`
                                    }
                                >
                                    {ext}
                                    {loaded ? ' ✓' : ''}
                                </Button>
                            );
                        })}
                    </div>
                ) : null}
            </section>
        </div>
    );
}
