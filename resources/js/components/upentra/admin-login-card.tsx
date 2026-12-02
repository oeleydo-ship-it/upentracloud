import { Check, Copy, ExternalLink, Eye, EyeOff, KeyRound } from 'lucide-react';
import { useState } from 'react';
import { useClipboard } from '@/hooks/use-clipboard';
import type { AdminLogin } from '@/types/apps';

function Field({
    label,
    value,
    secret = false,
}: {
    label: string;
    value: string;
    secret?: boolean;
}) {
    const [copied, copy] = useClipboard();
    const [shown, setShown] = useState(!secret);

    return (
        <div className="rounded-lg border bg-muted/30 px-3 py-2">
            <div className="text-[11px] font-medium text-muted-foreground">
                {label}
            </div>
            <div className="mt-1 flex items-center justify-between gap-1.5">
                <code className="min-w-0 truncate font-mono text-xs font-semibold">
                    {shown ? value : '•'.repeat(12)}
                </code>
                <div className="flex shrink-0 items-center gap-0.5">
                    {secret ? (
                        <button
                            type="button"
                            onClick={() => setShown((s) => !s)}
                            aria-label={`${shown ? 'Hide' : 'Show'} ${label}`}
                            className="rounded p-0.5 text-primary hover:bg-primary/10"
                        >
                            {shown ? (
                                <EyeOff className="size-3.5" />
                            ) : (
                                <Eye className="size-3.5" />
                            )}
                        </button>
                    ) : null}
                    <button
                        type="button"
                        onClick={() => copy(value)}
                        aria-label={`Copy ${label}`}
                        className="rounded p-0.5 text-primary hover:bg-primary/10"
                    >
                        {copied === value ? (
                            <Check className="size-3.5 text-live" />
                        ) : (
                            <Copy className="size-3.5" />
                        )}
                    </button>
                </div>
            </div>
        </div>
    );
}

/** The app's admin sign-in, set up at install, or how to create it on first visit. */
export function AdminLoginCard({ login }: { login: AdminLogin }) {
    const firstVisit = login.setup === 'first_visit';

    return (
        <section
            aria-labelledby="admin-login"
            className="rounded-xl border bg-card p-6 shadow-2xs"
        >
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2
                        id="admin-login"
                        className="flex items-center gap-2 text-base font-semibold"
                    >
                        <KeyRound className="size-4 text-primary" />
                        Admin login
                    </h2>
                    <p className="mt-0.5 text-xs text-muted-foreground">
                        {firstVisit
                            ? 'Create the admin account on first visit.'
                            : 'Upentra set up this account when it installed the app.'}
                    </p>
                </div>
                {login.url ? (
                    <a
                        href={login.url}
                        target="_blank"
                        rel="noreferrer"
                        className="inline-flex items-center gap-1.5 rounded-md border px-2.5 py-1 text-xs font-medium text-primary hover:bg-primary/5"
                    >
                        {firstVisit ? 'Open the app' : 'Open the sign-in page'}
                        <ExternalLink className="size-3.5" />
                    </a>
                ) : null}
            </div>

            {!firstVisit ? (
                <div className="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    {login.url ? (
                        <Field label="Login URL" value={login.url} />
                    ) : null}
                    {login.username ? (
                        <Field
                            label={login.usernameLabel}
                            value={login.username}
                        />
                    ) : null}
                    {login.password ? (
                        <Field
                            label={login.passwordLabel}
                            value={login.password}
                            secret
                        />
                    ) : login.hasPassword ? (
                        <div className="rounded-lg border bg-muted/30 px-3 py-2">
                            <div className="text-[11px] font-medium text-muted-foreground">
                                {login.passwordLabel}
                            </div>
                            <p className="mt-1 text-xs text-muted-foreground">
                                Ask a team admin; your role can&apos;t see it.
                            </p>
                        </div>
                    ) : null}
                </div>
            ) : null}

            {login.note ? (
                <p className="mt-3 text-xs text-muted-foreground">
                    {login.note}
                </p>
            ) : null}
        </section>
    );
}
