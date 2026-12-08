import { router } from '@inertiajs/react';
import { CheckCircle2, CircleHelp, Loader2, XCircle } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { postJson } from '@/lib/json-request';

type Check = { label: string; ok: boolean | null; detail: string };

type Report = {
    verdict:
        | 'ok'
        | 'port_changed'
        | 'port_unconfirmed'
        | 'blocked'
        | 'not_listening'
        | 'down'
        | 'key_refused'
        | 'host_key_changed';
    title: string;
    message: string;
    steps: string[];
    checks: Check[];
    port: number;
    repaired: boolean;
};

const tone: Record<Report['verdict'], string> = {
    ok: 'border-emerald-500/40 bg-emerald-500/5 text-emerald-700 dark:text-emerald-400',
    port_changed:
        'border-emerald-500/40 bg-emerald-500/5 text-emerald-700 dark:text-emerald-400',
    port_unconfirmed:
        'border-amber-500/40 bg-amber-500/5 text-amber-700 dark:text-amber-400',
    blocked:
        'border-amber-500/40 bg-amber-500/5 text-amber-700 dark:text-amber-400',
    not_listening:
        'border-amber-500/40 bg-amber-500/5 text-amber-700 dark:text-amber-400',
    key_refused:
        'border-amber-500/40 bg-amber-500/5 text-amber-700 dark:text-amber-400',
    down: 'border-destructive/40 bg-destructive/5 text-destructive',
    host_key_changed: 'border-destructive/40 bg-destructive/5 text-destructive',
};

/**
 * Settings → Connection check: works out from the outside why Upentra can't reach the
 * server (down, port blocked, SSH moved) and follows a moved SSH port when the host key
 * proves it's the same server.
 */
export function ConnectionCheck({
    serverUlid,
    canManage,
}: {
    serverUlid: string;
    canManage: boolean;
}) {
    const [running, setRunning] = useState(false);
    const [report, setReport] = useState<Report | null>(null);
    const [error, setError] = useState<string | null>(null);

    const run = async () => {
        setRunning(true);
        setError(null);
        const { ok, data } = await postJson<Report & { message?: string }>(
            `/servers/${serverUlid}/connection-check`,
            {},
        );
        setRunning(false);

        if (!ok) {
            setError(data.message ?? "Couldn't run the check. Try again.");

            return;
        }

        setReport(data);

        if (data.repaired) {
            router.reload({ only: ['server'] });
        }
    };

    return (
        <section className="rounded-xl border bg-card p-6">
            <div className="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <h2 className="text-base font-semibold">
                        Connection check
                    </h2>
                    <p className="mt-1 max-w-md text-xs text-muted-foreground">
                        Finds out why Upentra can't reach this server: down, SSH
                        port blocked, or SSH moved to another port. A moved port
                        is followed automatically when the server proves it's
                        the same machine (same host key).
                    </p>
                </div>
                {canManage ? (
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={run}
                        disabled={running}
                    >
                        {running ? (
                            <Loader2 className="mr-1.5 size-3.5 animate-spin" />
                        ) : null}
                        {running ? 'Checking…' : 'Check & repair'}
                    </Button>
                ) : null}
            </div>

            {error ? (
                <p className="mt-4 text-sm text-destructive">{error}</p>
            ) : null}

            {report ? (
                <div className="mt-4 flex flex-col gap-3">
                    <div
                        role="status"
                        className={`rounded-lg border p-3 ${tone[report.verdict]}`}
                    >
                        <p className="font-medium">{report.title}</p>
                        <p className="mt-0.5 text-sm text-foreground">
                            {report.message}
                        </p>
                    </div>

                    <ul className="flex flex-col gap-1.5 text-xs">
                        {report.checks.map((c) => (
                            <li
                                key={c.label}
                                className="flex items-start gap-2"
                            >
                                {c.ok === true ? (
                                    <CheckCircle2 className="mt-0.5 size-3.5 shrink-0 text-emerald-600" />
                                ) : c.ok === false ? (
                                    <XCircle className="mt-0.5 size-3.5 shrink-0 text-destructive" />
                                ) : (
                                    <CircleHelp className="mt-0.5 size-3.5 shrink-0 text-amber-600" />
                                )}
                                <span>
                                    <span className="font-medium">
                                        {c.label}:
                                    </span>{' '}
                                    <span className="text-muted-foreground">
                                        {c.detail}
                                    </span>
                                </span>
                            </li>
                        ))}
                    </ul>

                    {report.steps.length > 0 ? (
                        <div>
                            <p className="text-xs font-medium">What to do</p>
                            <ol className="mt-1 list-decimal space-y-1 pl-5 text-xs text-muted-foreground">
                                {report.steps.map((s) => (
                                    <li key={s}>{s}</li>
                                ))}
                            </ol>
                        </div>
                    ) : null}
                </div>
            ) : null}
        </section>
    );
}
