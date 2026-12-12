import { FileText, Play, RotateCw, Square, Trash2 } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { jsonRequest } from '@/lib/json-request';
import { cn } from '@/lib/utils';

type Container = {
    id: string;
    name: string;
    image: string;
    state: string;
    status: string;
    ports: string;
    created: string;
    project: string | null;
};
type DockerState = {
    installed: boolean;
    containers: Container[];
    images: Array<{
        id: string;
        repository: string;
        tag: string;
        size: string;
        created: string;
    }>;
    volumes: Array<{ name: string; driver: string }>;
    disk: Array<{
        type: string;
        total: string;
        active: string;
        size: string;
        reclaimable: string;
    }>;
};

export function DockerTab({
    serverUlid,
    canManage,
    canOperate,
}: {
    serverUlid: string;
    canManage: boolean;
    canOperate: boolean;
}) {
    const base = `/servers/${serverUlid}/tools/docker`;
    const [state, setState] = useState<DockerState | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState<string | null>(null);
    const [log, setLog] = useState<{ name: string; content: string } | null>(
        null,
    );

    const load = useCallback(() => {
        jsonRequest<DockerState>('GET', base)
            .then((s) => {
                setState(s);
                setError(null);
            })
            .catch((e: Error) => setError(e.message));
    }, [base]);

    useEffect(() => load(), [load]);

    const act = (key: string, url: string, question: string) => {
        if (!window.confirm(question)) {
            return;
        }
        setBusy(key);
        setError(null);
        jsonRequest('POST', url)
            .then(() => load())
            .catch((e: Error) => setError(e.message))
            .finally(() => setBusy(null));
    };

    const [installQueued, setInstallQueued] = useState(false);

    const install = () => {
        if (
            !window.confirm(
                'Install Docker Engine on this server? It runs as a server task and takes a few minutes.',
            )
        ) {
            return;
        }
        setBusy('install');
        setError(null);
        jsonRequest('POST', `${base}/install`)
            .then(() => setInstallQueued(true))
            .catch((e: Error) => setError(e.message))
            .finally(() => setBusy(null));
    };

    if (state && !state.installed) {
        return (
            <div className="flex flex-col items-start gap-3">
                <p className="text-sm text-muted-foreground">
                    Docker is not installed on this server. Docker apps and
                    Go and Rust services build and run in Docker.
                </p>
                {error ? (
                    <p role="alert" className="text-sm text-destructive">
                        {error}
                    </p>
                ) : null}
                {installQueued ? (
                    <p className="text-sm">
                        Installing Docker. Follow it in the server's tasks,
                        then reload this tab.
                    </p>
                ) : canManage ? (
                    <Button
                        size="sm"
                        disabled={busy !== null}
                        onClick={install}
                    >
                        Install Docker
                    </Button>
                ) : null}
            </div>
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

            {state && state.disk.length > 0 ? (
                <section className="rounded-xl border bg-card p-4 shadow-2xs">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h2 className="text-sm font-semibold">Disk use</h2>
                        {canManage ? (
                            <div className="flex gap-2">
                                <Button
                                    size="sm"
                                    variant="outline"
                                    disabled={busy !== null}
                                    onClick={() =>
                                        act(
                                            'prune-images',
                                            `${base}/prune/images`,
                                            'Remove dangling (untagged) images?',
                                        )
                                    }
                                >
                                    Prune dangling images
                                </Button>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    disabled={busy !== null}
                                    onClick={() =>
                                        act(
                                            'prune-cache',
                                            `${base}/prune/build-cache`,
                                            'Remove the Docker build cache?',
                                        )
                                    }
                                >
                                    Prune build cache
                                </Button>
                            </div>
                        ) : null}
                    </div>
                    <dl className="mt-3 grid gap-3 text-xs sm:grid-cols-2 lg:grid-cols-4">
                        {state.disk.map((d) => (
                            <div key={d.type} className="rounded-lg border p-3">
                                <dt className="font-medium">{d.type}</dt>
                                <dd className="mt-1 text-muted-foreground">
                                    {d.size} · {d.active}/{d.total} active ·{' '}
                                    {d.reclaimable} reclaimable
                                </dd>
                            </div>
                        ))}
                    </dl>
                </section>
            ) : null}

            <section className="overflow-x-auto rounded-xl border bg-card shadow-2xs">
                <h2 className="px-4 pt-3 text-sm font-semibold">
                    Containers {state ? `(${state.containers.length})` : ''}
                </h2>
                <table className="mt-2 w-full text-sm">
                    <thead className="border-y bg-muted/30 text-left text-xs text-muted-foreground">
                        <tr>
                            <th className="px-4 py-2 font-medium">Name</th>
                            <th className="px-4 py-2 font-medium">Image</th>
                            <th className="px-4 py-2 font-medium">Status</th>
                            <th className="px-4 py-2 font-medium">Ports</th>
                            <th className="px-4 py-2 text-right font-medium">
                                Actions
                            </th>
                        </tr>
                    </thead>
                    <tbody className="divide-y">
                        {state === null ? (
                            <tr>
                                <td
                                    colSpan={5}
                                    className="px-4 py-6 text-center text-muted-foreground"
                                >
                                    Loading…
                                </td>
                            </tr>
                        ) : state.containers.length === 0 ? (
                            <tr>
                                <td
                                    colSpan={5}
                                    className="px-4 py-6 text-center text-muted-foreground"
                                >
                                    No containers.
                                </td>
                            </tr>
                        ) : null}
                        {state?.containers.map((c) => {
                            const running = c.state === 'running';
                            const key = (a: string) => `${c.id}:${a}`;
                            return (
                                <tr key={c.id} className="align-top">
                                    <td className="px-4 py-2">
                                        <div className="font-mono text-xs font-medium">
                                            {c.name}
                                        </div>
                                        <div className="text-[11px] text-muted-foreground">
                                            {c.id}
                                            {c.project ? ` · ${c.project}` : ''}
                                        </div>
                                    </td>
                                    <td
                                        className="max-w-[220px] truncate px-4 py-2 font-mono text-xs"
                                        title={c.image}
                                    >
                                        {c.image}
                                    </td>
                                    <td className="px-4 py-2 text-xs">
                                        <span
                                            className={cn(
                                                'rounded-full px-2 py-0.5 font-medium',
                                                running
                                                    ? 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-400'
                                                    : 'bg-muted text-muted-foreground',
                                            )}
                                        >
                                            {c.state}
                                        </span>
                                        <div className="mt-0.5 text-muted-foreground">
                                            {c.status}
                                        </div>
                                    </td>
                                    <td className="max-w-[220px] px-4 py-2 font-mono text-[11px] break-all text-muted-foreground">
                                        {c.ports || '—'}
                                    </td>
                                    <td className="px-4 py-2">
                                        <div className="flex justify-end gap-1">
                                            <Button
                                                variant="ghost"
                                                size="icon"
                                                className="size-7"
                                                aria-label={`Logs of ${c.name}`}
                                                onClick={() =>
                                                    jsonRequest<{
                                                        content: string;
                                                    }>(
                                                        'GET',
                                                        `${base}/containers/${encodeURIComponent(c.id)}/logs`,
                                                    )
                                                        .then((r) =>
                                                            setLog({
                                                                name: c.name,
                                                                content:
                                                                    r.content,
                                                            }),
                                                        )
                                                        .catch((e: Error) =>
                                                            setError(e.message),
                                                        )
                                                }
                                            >
                                                <FileText className="size-3.5" />
                                            </Button>
                                            {canOperate ? (
                                                <>
                                                    <Button
                                                        variant="ghost"
                                                        size="icon"
                                                        className="size-7"
                                                        aria-label={`Restart ${c.name}`}
                                                        disabled={busy !== null}
                                                        onClick={() =>
                                                            act(
                                                                key('restart'),
                                                                `${base}/containers/${c.id}/restart`,
                                                                `Restart ${c.name}?`,
                                                            )
                                                        }
                                                    >
                                                        <RotateCw className="size-3.5" />
                                                    </Button>
                                                    {running ? (
                                                        <Button
                                                            variant="ghost"
                                                            size="icon"
                                                            className="size-7"
                                                            aria-label={`Stop ${c.name}`}
                                                            disabled={
                                                                busy !== null
                                                            }
                                                            onClick={() =>
                                                                act(
                                                                    key('stop'),
                                                                    `${base}/containers/${c.id}/stop`,
                                                                    `Stop ${c.name}? Its app goes down.`,
                                                                )
                                                            }
                                                        >
                                                            <Square className="size-3.5" />
                                                        </Button>
                                                    ) : (
                                                        <Button
                                                            variant="ghost"
                                                            size="icon"
                                                            className="size-7"
                                                            aria-label={`Start ${c.name}`}
                                                            disabled={
                                                                busy !== null
                                                            }
                                                            onClick={() =>
                                                                act(
                                                                    key(
                                                                        'start',
                                                                    ),
                                                                    `${base}/containers/${c.id}/start`,
                                                                    `Start ${c.name}?`,
                                                                )
                                                            }
                                                        >
                                                            <Play className="size-3.5" />
                                                        </Button>
                                                    )}
                                                </>
                                            ) : null}
                                            {canManage && !running ? (
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                    className="size-7 text-destructive"
                                                    aria-label={`Remove ${c.name}`}
                                                    disabled={busy !== null}
                                                    onClick={() =>
                                                        act(
                                                            key('remove'),
                                                            `${base}/containers/${c.id}/remove`,
                                                            `Remove the stopped container ${c.name}? Its volumes stay.`,
                                                        )
                                                    }
                                                >
                                                    <Trash2 className="size-3.5" />
                                                </Button>
                                            ) : null}
                                        </div>
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </section>

            {log ? (
                <section
                    aria-label={`Logs of ${log.name}`}
                    className="overflow-hidden rounded-xl border bg-graphite text-[#d9dfe4]"
                >
                    <div className="flex items-center justify-between border-b border-white/10 px-4 py-2 text-xs">
                        <span className="font-mono">
                            {log.name} — last 200 lines
                        </span>
                        <button
                            type="button"
                            onClick={() => setLog(null)}
                            className="rounded border border-white/15 px-2 py-0.5 hover:bg-white/10"
                        >
                            Close
                        </button>
                    </div>
                    <pre className="max-h-96 overflow-auto p-4 font-mono text-xs break-words whitespace-pre-wrap">
                        {log.content || '(no output)'}
                    </pre>
                </section>
            ) : null}

            {state ? (
                <div className="grid gap-5 lg:grid-cols-2">
                    <section className="rounded-xl border bg-card p-4 shadow-2xs">
                        <h2 className="text-sm font-semibold">
                            Images ({state.images.length})
                        </h2>
                        <ul className="mt-2 divide-y text-xs">
                            {state.images.map((i) => (
                                <li
                                    key={`${i.id}${i.tag}`}
                                    className="flex justify-between gap-3 py-1.5"
                                >
                                    <span className="truncate font-mono">
                                        {i.repository}:{i.tag}
                                    </span>
                                    <span className="shrink-0 text-muted-foreground">
                                        {i.size} · {i.created}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </section>
                    <section className="rounded-xl border bg-card p-4 shadow-2xs">
                        <h2 className="text-sm font-semibold">
                            Volumes ({state.volumes.length})
                        </h2>
                        <ul className="mt-2 divide-y text-xs">
                            {state.volumes.map((v) => (
                                <li
                                    key={v.name}
                                    className="flex justify-between gap-3 py-1.5"
                                >
                                    <span className="truncate font-mono">
                                        {v.name}
                                    </span>
                                    <span className="text-muted-foreground">
                                        {v.driver}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </section>
                </div>
            ) : null}
        </div>
    );
}
