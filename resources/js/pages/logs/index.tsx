import { Head, Link } from '@inertiajs/react';
import { Check, Copy, Download, RefreshCw, Rocket } from 'lucide-react';
import {
    type FormEvent,
    useCallback,
    useEffect,
    useMemo,
    useState,
} from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useClipboard } from '@/hooks/use-clipboard';

type ServerOption = { ulid: string; name: string; ready: boolean };
type AppOption = {
    ulid: string;
    name: string;
    serverUlid: string | null;
    docker: boolean;
};
type WorkerOption = {
    ulid: string;
    serverUlid: string | null;
    kind: string;
    label: string;
};
type Source = { key: string; label: string; since?: boolean };

type Result = {
    content: string;
    truncated: boolean;
    supportsSince: boolean;
    readAt: string;
};

const LEVELS = [
    { key: 'all', label: 'Everything' },
    { key: 'warning', label: 'Warnings and errors' },
    { key: 'error', label: 'Errors only' },
];

/** Value of a <select> that combines the scope (server / app / worker) and source. */
type Choice =
    | { scope: 'server'; source: string }
    | { scope: 'app'; app: string; source: string }
    | { scope: 'worker'; worker: string };

function encode(c: Choice): string {
    return c.scope === 'server'
        ? `server:${c.source}`
        : c.scope === 'app'
          ? `app:${c.app}:${c.source}`
          : `worker:${c.worker}`;
}

function decode(value: string): Choice | null {
    const [scope, a, b] = value.split(':');
    if (scope === 'server' && a) {
        return { scope, source: a };
    }
    if (scope === 'app' && a && b) {
        return { scope, app: a, source: b };
    }
    if (scope === 'worker' && a) {
        return { scope, worker: a };
    }
    return null;
}

export default function LogsIndex({
    servers,
    apps,
    workers,
    serverSources,
    appSources,
    initial,
}: {
    servers: ServerOption[];
    apps: AppOption[];
    workers: WorkerOption[];
    serverSources: Source[];
    appSources: Source[];
    initial: {
        server?: string;
        app?: string;
        worker?: string;
        source?: string;
    };
}) {
    const [server, setServer] = useState(
        initial.server ??
            servers.find((s) => s.ready)?.ulid ??
            servers[0]?.ulid ??
            '',
    );
    const [choice, setChoice] = useState<string>(() => {
        if (initial.worker) {
            return encode({ scope: 'worker', worker: initial.worker });
        }
        if (initial.app) {
            return encode({
                scope: 'app',
                app: initial.app,
                source: initial.source ?? 'app',
            });
        }
        return encode({
            scope: 'server',
            source: initial.source ?? 'nginx_error',
        });
    });
    const [level, setLevel] = useState('all');
    const [lines, setLines] = useState('200');
    const [since, setSince] = useState('');
    const [query, setQuery] = useState('');
    const [result, setResult] = useState<Result | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [loading, setLoading] = useState(false);
    const [copied, copy] = useClipboard();

    const serverApps = apps.filter((a) => a.serverUlid === server);
    const serverWorkers = workers.filter((w) => w.serverUlid === server);
    const selected = decode(choice);
    const sinceApplies =
        selected?.scope === 'server'
            ? (serverSources.find((s) => s.key === selected.source)?.since ??
              false)
            : selected?.scope === 'app'
              ? selected.source !== 'app_nginx_access'
              : true;
    const serverInfo = servers.find((s) => s.ulid === server);

    // When the server changes, keep a server-wide source; app/worker choices belong to one server.
    useEffect(() => {
        const c = decode(choice);
        if (
            c &&
            c.scope === 'app' &&
            !serverApps.some((a) => a.ulid === c.app)
        ) {
            setChoice(encode({ scope: 'server', source: 'nginx_error' }));
        }
        if (
            c &&
            c.scope === 'worker' &&
            !serverWorkers.some((w) => w.ulid === c.worker)
        ) {
            setChoice(encode({ scope: 'server', source: 'nginx_error' }));
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [server]);

    const params = useMemo(() => {
        const p = new URLSearchParams({ server, level, lines });
        if (selected?.scope === 'server') {
            p.set('source', selected.source);
        } else if (selected?.scope === 'app') {
            p.set('app', selected.app);
            p.set('source', selected.source);
        } else if (selected?.scope === 'worker') {
            p.set('worker', selected.worker);
            p.set('source', 'worker');
        }
        if (query.trim() !== '') {
            p.set('q', query.trim());
        }
        if (since !== '' && sinceApplies) {
            p.set('since', since);
        }
        return p;
    }, [server, level, lines, selected, query, since, sinceApplies]);

    const load = useCallback(() => {
        if (!server || !selected) {
            return;
        }
        setLoading(true);
        setError(null);
        fetch(`/logs/read?${params.toString()}`, {
            headers: { Accept: 'application/json' },
        })
            .then(async (r) => {
                const body = await r.json().catch(() => ({}));
                if (!r.ok) {
                    throw new Error(
                        body.error ??
                            body.message ??
                            `Couldn't read the log (HTTP ${r.status}).`,
                    );
                }
                return body as Result;
            })
            .then((body) => setResult(body))
            .catch((e: Error) => {
                setResult(null);
                setError(e.message);
            })
            .finally(() => setLoading(false));
    }, [params, server, selected]);

    // Read when the log or a dropdown filter changes; text fields apply on submit.
    useEffect(() => {
        load();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [server, choice, level, lines]);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        load();
    };

    const download = () => {
        if (!result) {
            return;
        }
        const blob = new Blob([result.content], { type: 'text/plain' });
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = `${serverInfo?.name ?? 'server'}-${choice.replace(/[^a-z0-9]+/gi, '-')}.log`;
        a.click();
        URL.revokeObjectURL(a.href);
    };

    return (
        <>
            <Head title="Logs" />
            <div className="mx-auto flex w-full max-w-[1300px] flex-1 flex-col gap-5 p-6 lg:p-10">
                <header className="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight">
                            Logs
                        </h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Read any log of this project&apos;s servers, apps
                            and workers, live from the server. Nothing is copied
                            into Upentra.
                        </p>
                    </div>
                    <Button variant="outline" size="sm" asChild>
                        <Link href="/deployments">
                            <Rocket className="mr-1.5 size-3.5" />
                            Deploy logs
                        </Link>
                    </Button>
                </header>

                {servers.length === 0 ? (
                    <div className="rounded-xl border border-dashed p-10 text-center text-sm text-muted-foreground">
                        Add a server to read its logs.
                    </div>
                ) : (
                    <form
                        onSubmit={submit}
                        className="grid gap-3 rounded-xl border bg-card p-4 shadow-2xs md:grid-cols-2 xl:grid-cols-6"
                    >
                        <label className="flex flex-col gap-1 text-xs text-muted-foreground">
                            Server
                            <select
                                value={server}
                                onChange={(e) => setServer(e.target.value)}
                                className="h-9 rounded-md border border-input bg-background px-2 text-sm text-foreground"
                            >
                                {servers.map((s) => (
                                    <option key={s.ulid} value={s.ulid}>
                                        {s.name}
                                        {s.ready ? '' : ' (not ready)'}
                                    </option>
                                ))}
                            </select>
                        </label>
                        <label className="flex flex-col gap-1 text-xs text-muted-foreground xl:col-span-2">
                            Log
                            <select
                                value={choice}
                                onChange={(e) => setChoice(e.target.value)}
                                className="h-9 rounded-md border border-input bg-background px-2 text-sm text-foreground"
                            >
                                <optgroup label="Server">
                                    {serverSources.map((s) => (
                                        <option
                                            key={s.key}
                                            value={encode({
                                                scope: 'server',
                                                source: s.key,
                                            })}
                                        >
                                            {s.label}
                                        </option>
                                    ))}
                                </optgroup>
                                {serverApps.map((a) => (
                                    <optgroup
                                        key={a.ulid}
                                        label={`App · ${a.name}`}
                                    >
                                        {appSources.map((s) => (
                                            <option
                                                key={s.key}
                                                value={encode({
                                                    scope: 'app',
                                                    app: a.ulid,
                                                    source: s.key,
                                                })}
                                            >
                                                {a.name}:{' '}
                                                {s.key === 'app'
                                                    ? a.docker
                                                        ? 'containers'
                                                        : 'application log'
                                                    : s.label.toLowerCase()}
                                            </option>
                                        ))}
                                    </optgroup>
                                ))}
                                {serverWorkers.length > 0 ? (
                                    <optgroup label="Workers">
                                        {serverWorkers.map((w) => (
                                            <option
                                                key={w.ulid}
                                                value={encode({
                                                    scope: 'worker',
                                                    worker: w.ulid,
                                                })}
                                            >
                                                {w.label}
                                            </option>
                                        ))}
                                    </optgroup>
                                ) : null}
                            </select>
                        </label>
                        <label className="flex flex-col gap-1 text-xs text-muted-foreground">
                            Level
                            <select
                                value={level}
                                onChange={(e) => setLevel(e.target.value)}
                                className="h-9 rounded-md border border-input bg-background px-2 text-sm text-foreground"
                            >
                                {LEVELS.map((l) => (
                                    <option key={l.key} value={l.key}>
                                        {l.label}
                                    </option>
                                ))}
                            </select>
                        </label>
                        <label className="flex flex-col gap-1 text-xs text-muted-foreground">
                            Since
                            <Input
                                type="datetime-local"
                                value={since}
                                onChange={(e) => setSince(e.target.value)}
                                disabled={!sinceApplies}
                                title={
                                    sinceApplies
                                        ? 'Server time'
                                        : "This log's lines have no timestamp to filter on"
                                }
                                className="h-9"
                            />
                        </label>
                        <label className="flex flex-col gap-1 text-xs text-muted-foreground">
                            Last lines
                            <select
                                value={lines}
                                onChange={(e) => setLines(e.target.value)}
                                className="h-9 rounded-md border border-input bg-background px-2 text-sm text-foreground"
                            >
                                {['50', '200', '500', '1000'].map((n) => (
                                    <option key={n} value={n}>
                                        {n}
                                    </option>
                                ))}
                            </select>
                        </label>
                        <div className="flex gap-2 md:col-span-2 xl:col-span-6">
                            <Input
                                type="search"
                                value={query}
                                onChange={(e) => setQuery(e.target.value)}
                                placeholder="Search text (exact, not case-sensitive)"
                                aria-label="Search text"
                                className="h-9"
                            />
                            <Button type="submit" disabled={loading}>
                                <RefreshCw
                                    className={`mr-1.5 size-3.5 ${loading ? 'animate-spin' : ''}`}
                                />
                                {loading ? 'Reading…' : 'Read'}
                            </Button>
                        </div>
                    </form>
                )}

                {error ? (
                    <p
                        role="alert"
                        className="rounded-md border border-destructive/30 bg-destructive/5 p-3 text-sm text-destructive"
                    >
                        {error}
                    </p>
                ) : null}

                {result ? (
                    <section
                        aria-label="Log output"
                        className="overflow-hidden rounded-xl border bg-graphite text-[#d9dfe4]"
                    >
                        <div className="flex flex-wrap items-center gap-2 border-b border-white/10 px-3 py-2 text-xs text-[#9aa5b1]">
                            <span>
                                {result.content === ''
                                    ? 'No matching lines.'
                                    : `${result.content.split('\n').filter(Boolean).length} lines`}
                                {' · read '}
                                {new Date(result.readAt).toLocaleTimeString()}
                                {result.truncated
                                    ? ' · cut to the last 512 KB'
                                    : ''}
                                {since !== '' && !result.supportsSince
                                    ? ' · "since" does not apply to this log'
                                    : ''}
                            </span>
                            <span className="ml-auto flex gap-2">
                                <button
                                    type="button"
                                    onClick={() => void copy(result.content)}
                                    className="inline-flex h-7 items-center gap-1.5 rounded border border-white/15 px-2 text-[#d9dfe4] hover:bg-white/10"
                                >
                                    {copied === result.content ? (
                                        <Check className="size-3.5" />
                                    ) : (
                                        <Copy className="size-3.5" />
                                    )}
                                    Copy
                                </button>
                                <button
                                    type="button"
                                    onClick={download}
                                    className="inline-flex h-7 items-center gap-1.5 rounded border border-white/15 px-2 text-[#d9dfe4] hover:bg-white/10"
                                >
                                    <Download className="size-3.5" />
                                    Download
                                </button>
                            </span>
                        </div>
                        <pre className="max-h-[36rem] min-h-40 overflow-auto p-4 font-mono text-xs leading-relaxed break-words whitespace-pre-wrap">
                            {result.content === ''
                                ? 'Nothing to show.'
                                : result.content}
                        </pre>
                    </section>
                ) : null}
            </div>
        </>
    );
}

LogsIndex.layout = {
    breadcrumbs: [{ title: 'Logs', href: '/logs' }],
};
