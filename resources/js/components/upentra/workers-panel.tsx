import { router, useForm, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { OutOfSync } from '@/components/upentra/out-of-sync';
import { StatusDot } from '@/components/upentra/status-dot';
import type { WorkerRow, WorkerState } from '@/types/operate';

const STATE: Record<
    WorkerState,
    {
        label: string;
        tone: 'ready' | 'running' | 'pending' | 'failed' | 'offline';
    }
> = {
    running: { label: 'Running', tone: 'ready' },
    starting: { label: 'Starting', tone: 'running' },
    stopped: { label: 'Stopped', tone: 'offline' },
    fatal: { label: 'Keeps crashing', tone: 'failed' },
    unknown: { label: 'Unknown', tone: 'pending' },
};

/** Polls live Supervisor state every 10 s while the tab is open. */
function useWorkerStates(
    serverUlid: string,
    enabled: boolean,
): Record<string, WorkerState> {
    const [states, setStates] = useState<Record<string, WorkerState>>({});

    useEffect(() => {
        if (!enabled) {
            return;
        }

        const controller = new AbortController();
        const load = () =>
            fetch(`/servers/${serverUlid}/workers/status`, {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            })
                .then((r) => (r.ok ? r.json() : Promise.reject(r)))
                .then((body: Record<string, WorkerState>) => setStates(body))
                .catch(() => undefined);

        void load();
        const timer = window.setInterval(() => void load(), 10_000);

        return () => {
            controller.abort();
            window.clearInterval(timer);
        };
    }, [serverUlid, enabled]);

    return states;
}

export function WorkersPanel({
    serverUlid,
    workers,
    laravelApps,
    outOfSync,
    canManage,
}: {
    serverUlid: string;
    workers: WorkerRow[];
    laravelApps: { ulid: string; name: string }[];
    outOfSync: boolean;
    canManage: boolean;
}) {
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const states = useWorkerStates(serverUlid, workers.length > 0);
    const form = useForm({ command: '', processes: 1 });
    const [queueProcesses, setQueueProcesses] = useState(1);
    const base = `/servers/${serverUlid}/workers`;
    const post = (url: string, data: Record<string, string | number> = {}) =>
        router.post(url, data, { preserveScroll: true });

    const add = (event: FormEvent) => {
        event.preventDefault();
        form.post(base, {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    };

    return (
        <div className="flex max-w-4xl flex-col gap-6">
            {outOfSync ? (
                <OutOfSync
                    what="workers"
                    canRetry={canManage}
                    onRetry={() => post(`${base}/sync`)}
                />
            ) : null}

            {workers.length === 0 ? (
                <p className="text-muted-foreground">
                    No queue workers yet. Supervisor keeps them running and
                    restarts them if they crash.
                </p>
            ) : (
                <ul className="divide-y rounded-lg border bg-card">
                    {workers.map((worker) => {
                        const state = STATE[states[worker.ulid] ?? 'unknown'];

                        return (
                            <li
                                key={worker.ulid}
                                className="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3"
                            >
                                <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                                    <code className="truncate font-mono text-sm">
                                        {worker.command}
                                    </code>
                                    <span className="truncate text-xs text-muted-foreground">
                                        {worker.processes === 1
                                            ? '1 process'
                                            : `${worker.processes} processes`}{' '}
                                        in{' '}
                                        <span className="font-mono">
                                            {worker.directory}
                                        </span>
                                    </span>
                                </div>
                                <StatusDot
                                    status={state.tone}
                                    label={state.label}
                                />
                                {canManage ? (
                                    <div className="flex gap-1">
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={() =>
                                                post(
                                                    `${base}/${worker.ulid}/restart`,
                                                )
                                            }
                                        >
                                            Restart
                                        </Button>
                                        {states[worker.ulid] === 'stopped' ? (
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                onClick={() =>
                                                    post(
                                                        `${base}/${worker.ulid}/start`,
                                                    )
                                                }
                                            >
                                                Start
                                            </Button>
                                        ) : (
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                onClick={() =>
                                                    post(
                                                        `${base}/${worker.ulid}/stop`,
                                                    )
                                                }
                                            >
                                                Stop
                                            </Button>
                                        )}
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            className="text-destructive"
                                            aria-label={`Delete worker ${worker.command}`}
                                            onClick={() => {
                                                if (
                                                    window.confirm(
                                                        'Delete this worker? Supervisor stops it.',
                                                    )
                                                ) {
                                                    router.delete(
                                                        `${base}/${worker.ulid}`,
                                                        {
                                                            preserveScroll: true,
                                                        },
                                                    );
                                                }
                                            }}
                                        >
                                            Delete
                                        </Button>
                                    </div>
                                ) : null}
                            </li>
                        );
                    })}
                </ul>
            )}
            <InputError message={errors.worker} />

            {canManage && laravelApps.length > 0 ? (
                <div className="flex flex-wrap items-center gap-2">
                    <Label htmlFor="queue-processes" className="text-sm">
                        Laravel queue workers
                    </Label>
                    <Input
                        id="queue-processes"
                        type="number"
                        min={1}
                        max={10}
                        value={queueProcesses}
                        onChange={(e) =>
                            setQueueProcesses(Number(e.target.value))
                        }
                        className="w-20"
                    />
                    {laravelApps.map((app) => (
                        <Button
                            key={app.ulid}
                            size="sm"
                            variant="outline"
                            onClick={() =>
                                post(base, {
                                    queue_for: app.ulid,
                                    processes: queueProcesses,
                                })
                            }
                        >
                            Add for {app.name}
                        </Button>
                    ))}
                    <InputError message={errors.queue_for} />
                </div>
            ) : null}

            {canManage ? (
                <form
                    onSubmit={add}
                    className="flex flex-col gap-3 rounded-lg border bg-card p-4"
                >
                    <h2 className="text-base font-semibold">New worker</h2>
                    <div className="grid gap-1.5">
                        <Label htmlFor="worker-command">Command</Label>
                        <Input
                            id="worker-command"
                            value={form.data.command}
                            onChange={(e) =>
                                form.setData('command', e.target.value)
                            }
                            placeholder="node /home/upentra/apps/api/current/worker.js"
                            className="font-mono text-sm"
                            spellCheck={false}
                            autoComplete="off"
                        />
                        <InputError message={errors.command} />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="worker-processes">Processes</Label>
                        <Input
                            id="worker-processes"
                            type="number"
                            min={1}
                            max={10}
                            value={form.data.processes}
                            onChange={(e) =>
                                form.setData(
                                    'processes',
                                    Number(e.target.value),
                                )
                            }
                            className="w-24"
                        />
                        <InputError message={errors.processes} />
                    </div>
                    <div>
                        <Button disabled={form.processing}>Add worker</Button>
                    </div>
                </form>
            ) : null}
        </div>
    );
}
