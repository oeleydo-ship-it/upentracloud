import { Head, Link, router } from '@inertiajs/react';
import { FileText, Play, RefreshCw, RotateCw, Square } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

type ServerOption = { ulid: string; name: string; ready: boolean };
type WorkerRow = {
    ulid: string;
    id: number;
    kind: string;
    command: string;
    directory: string;
    processes: number;
    app: { ulid: string; name: string } | null;
    serverUlid: string | null;
};
type ProcessState = {
    name: string;
    state: string;
    pid: number | null;
    uptime: string | null;
    detail: string | null;
};
type Live = {
    workers: Record<string, { state: string; processes: ProcessState[] }>;
    top: Array<{
        pid: number;
        user: string;
        cpu: number;
        memory: number;
        elapsedSeconds: number;
        command: string;
    }>;
};

const KIND_LABEL: Record<string, string> = {
    queue: 'Queue',
    horizon: 'Horizon',
    reverb: 'Reverb',
    scheduler: 'Scheduler',
    custom: 'Custom',
};

const STATE_TONE: Record<string, string> = {
    running: 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-400',
    starting: 'bg-primary/10 text-primary',
    stopped: 'bg-muted text-muted-foreground',
    fatal: 'bg-red-500/15 text-red-700 dark:text-red-400',
    unknown: 'bg-muted text-muted-foreground',
};

function elapsed(seconds: number): string {
    const d = Math.floor(seconds / 86400);
    const h = Math.floor((seconds % 86400) / 3600);
    const m = Math.floor((seconds % 3600) / 60);
    return d > 0 ? `${d}d ${h}h` : h > 0 ? `${h}h ${m}m` : `${m}m`;
}

function ServerSection({
    server,
    workers,
    canManage,
}: {
    server: ServerOption;
    workers: WorkerRow[];
    canManage: boolean;
}) {
    const [live, setLive] = useState<Live | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [loading, setLoading] = useState(false);
    const [showTop, setShowTop] = useState(false);

    const load = useCallback(() => {
        if (!server.ready) {
            return;
        }
        setLoading(true);
        fetch(`/servers/${server.ulid}/processes`, {
            headers: { Accept: 'application/json' },
        })
            .then(async (r) => {
                const body = await r.json().catch(() => ({}));
                if (!r.ok) {
                    throw new Error(body.error ?? `HTTP ${r.status}`);
                }
                return body as Live;
            })
            .then((body) => {
                setLive(body);
                setError(null);
            })
            .catch((e: Error) => setError(e.message))
            .finally(() => setLoading(false));
    }, [server]);

    useEffect(() => {
        load();
    }, [load]);

    const control = (
        worker: WorkerRow,
        action: 'start' | 'stop' | 'restart',
    ) => {
        if (
            action !== 'start' &&
            !window.confirm(
                `${action === 'stop' ? 'Stop' : 'Restart'} ${KIND_LABEL[worker.kind] ?? worker.kind} worker #${worker.id} on ${server.name}?`,
            )
        ) {
            return;
        }
        router.post(
            `/servers/${server.ulid}/workers/${worker.ulid}/${action}`,
            {},
            { preserveScroll: true, onFinish: load },
        );
    };

    return (
        <section
            aria-labelledby={`server-${server.ulid}`}
            className="rounded-xl border bg-card shadow-2xs"
        >
            <div className="flex flex-wrap items-center justify-between gap-2 border-b px-4 py-3">
                <h2 id={`server-${server.ulid}`} className="font-semibold">
                    <Link
                        href={`/servers/${server.ulid}?tab=workers`}
                        className="text-primary hover:underline"
                    >
                        {server.name}
                    </Link>
                    {server.ready ? null : (
                        <span className="ml-2 text-xs font-normal text-muted-foreground">
                            not ready
                        </span>
                    )}
                </h2>
                <div className="flex gap-2">
                    <Button
                        variant="outline"
                        size="sm"
                        onClick={() => setShowTop((v) => !v)}
                        disabled={!server.ready}
                        aria-expanded={showTop}
                    >
                        {showTop ? 'Hide' : 'Show'} top processes
                    </Button>
                    <Button
                        variant="ghost"
                        size="sm"
                        onClick={load}
                        disabled={!server.ready || loading}
                        aria-label={`Refresh ${server.name}`}
                    >
                        <RefreshCw
                            className={cn(
                                'size-3.5',
                                loading && 'animate-spin',
                            )}
                        />
                    </Button>
                </div>
            </div>

            {error ? (
                <p role="alert" className="px-4 py-3 text-sm text-destructive">
                    {error}
                </p>
            ) : null}

            {workers.length === 0 ? (
                <p className="px-4 py-3 text-sm text-muted-foreground">
                    No workers on this server.
                </p>
            ) : (
                <ul className="divide-y">
                    {workers.map((w) => {
                        const state = live?.workers[w.ulid];
                        return (
                            <li
                                key={w.ulid}
                                className="flex flex-wrap items-start gap-x-4 gap-y-2 px-4 py-3"
                            >
                                <div className="min-w-[260px] flex-1">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <span className="rounded bg-primary/10 px-1.5 py-0.5 text-[11px] font-semibold text-primary">
                                            {KIND_LABEL[w.kind] ?? w.kind}
                                        </span>
                                        <span
                                            className={cn(
                                                'rounded-full px-2 py-0.5 text-[11px] font-medium',
                                                STATE_TONE[
                                                    state?.state ?? 'unknown'
                                                ],
                                            )}
                                        >
                                            {state
                                                ? state.state
                                                : loading
                                                  ? 'checking…'
                                                  : 'unknown'}
                                        </span>
                                        {w.app ? (
                                            <Link
                                                href={`/apps/${w.app.ulid}`}
                                                className="text-sm font-medium hover:underline"
                                            >
                                                {w.app.name}
                                            </Link>
                                        ) : null}
                                        <span className="text-xs text-muted-foreground">
                                            #{w.id} · {w.processes} process
                                            {w.processes === 1 ? '' : 'es'}
                                        </span>
                                    </div>
                                    <code
                                        className="mt-1 block truncate text-xs text-muted-foreground"
                                        title={w.command}
                                    >
                                        {w.command}
                                    </code>
                                    {state && state.processes.length > 0 ? (
                                        <ul className="mt-1.5 space-y-0.5 text-xs text-muted-foreground">
                                            {state.processes.map((p) => (
                                                <li
                                                    key={p.name}
                                                    className="font-mono"
                                                >
                                                    {p.name}: {p.state}
                                                    {p.pid
                                                        ? ` · pid ${p.pid}`
                                                        : ''}
                                                    {p.uptime
                                                        ? ` · up ${p.uptime}`
                                                        : ''}
                                                    {p.detail
                                                        ? ` · ${p.detail}`
                                                        : ''}
                                                </li>
                                            ))}
                                        </ul>
                                    ) : null}
                                </div>
                                <div className="flex flex-wrap gap-1">
                                    <Button variant="ghost" size="sm" asChild>
                                        <Link
                                            href={`/logs?server=${server.ulid}&worker=${w.ulid}`}
                                        >
                                            <FileText className="mr-1 size-3.5" />
                                            Log
                                        </Link>
                                    </Button>
                                    {canManage && server.ready ? (
                                        <>
                                            <Button
                                                variant="ghost"
                                                size="sm"
                                                onClick={() =>
                                                    control(w, 'restart')
                                                }
                                            >
                                                <RotateCw className="mr-1 size-3.5" />
                                                Restart
                                            </Button>
                                            {state?.state === 'stopped' ||
                                            state?.state === 'fatal' ? (
                                                <Button
                                                    variant="ghost"
                                                    size="sm"
                                                    onClick={() =>
                                                        control(w, 'start')
                                                    }
                                                >
                                                    <Play className="mr-1 size-3.5" />
                                                    Start
                                                </Button>
                                            ) : (
                                                <Button
                                                    variant="ghost"
                                                    size="sm"
                                                    onClick={() =>
                                                        control(w, 'stop')
                                                    }
                                                >
                                                    <Square className="mr-1 size-3.5" />
                                                    Stop
                                                </Button>
                                            )}
                                        </>
                                    ) : null}
                                </div>
                            </li>
                        );
                    })}
                </ul>
            )}

            {showTop && live ? (
                <div className="overflow-x-auto border-t">
                    <table className="w-full text-xs">
                        <caption className="px-4 pt-3 text-left text-sm font-medium">
                            Top {live.top.length} processes by CPU
                        </caption>
                        <thead className="text-left text-muted-foreground">
                            <tr>
                                <th className="px-4 py-2 font-medium">PID</th>
                                <th className="px-4 py-2 font-medium">User</th>
                                <th className="px-4 py-2 text-right font-medium">
                                    CPU %
                                </th>
                                <th className="px-4 py-2 text-right font-medium">
                                    Mem %
                                </th>
                                <th className="px-4 py-2 font-medium">
                                    Running for
                                </th>
                                <th className="px-4 py-2 font-medium">
                                    Command
                                </th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {live.top.map((p) => (
                                <tr key={p.pid}>
                                    <td className="px-4 py-1.5 font-mono">
                                        {p.pid}
                                    </td>
                                    <td className="px-4 py-1.5">{p.user}</td>
                                    <td className="px-4 py-1.5 text-right tabular-nums">
                                        {p.cpu.toFixed(1)}
                                    </td>
                                    <td className="px-4 py-1.5 text-right tabular-nums">
                                        {p.memory.toFixed(1)}
                                    </td>
                                    <td className="px-4 py-1.5">
                                        {elapsed(p.elapsedSeconds)}
                                    </td>
                                    <td
                                        className="max-w-[420px] truncate px-4 py-1.5 font-mono"
                                        title={p.command}
                                    >
                                        {p.command}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            ) : null}
        </section>
    );
}

export default function ProcessesIndex({
    servers,
    workers,
    canManage,
}: {
    servers: ServerOption[];
    workers: WorkerRow[];
    canManage: boolean;
}) {
    return (
        <>
            <Head title="Processes" />
            <div className="mx-auto flex w-full max-w-[1200px] flex-1 flex-col gap-5 p-6 lg:p-10">
                <header>
                    <h1 className="text-2xl font-bold tracking-tight">
                        Processes
                    </h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        Queue workers, Horizon, Reverb and custom daemons run by
                        Supervisor on each server, with their live state. Add or
                        edit workers on a server&apos;s Workers tab.
                    </p>
                </header>
                {servers.length === 0 ? (
                    <div className="rounded-xl border border-dashed p-10 text-center text-sm text-muted-foreground">
                        No servers yet.
                    </div>
                ) : (
                    servers.map((s) => (
                        <ServerSection
                            key={s.ulid}
                            server={s}
                            workers={workers.filter(
                                (w) => w.serverUlid === s.ulid,
                            )}
                            canManage={canManage}
                        />
                    ))
                )}
            </div>
        </>
    );
}

ProcessesIndex.layout = {
    breadcrumbs: [{ title: 'Processes', href: '/processes' }],
};
