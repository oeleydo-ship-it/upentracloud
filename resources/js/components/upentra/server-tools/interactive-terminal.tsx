import { liveEcho } from '@/lib/realtime';
import { FitAddon } from '@xterm/addon-fit';
import { Terminal } from '@xterm/xterm';
import '@xterm/xterm/css/xterm.css';
import { Power, RotateCcw } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { jsonRequest } from '@/lib/json-request';

type Status = 'idle' | 'starting' | 'open' | 'ended';

type OutputEvent = {
    seq: number;
    kind: 'output' | 'ready' | 'ended' | 'error';
    data: string;
    message: string | null;
};

const encoder = new TextEncoder();

function toBase64(text: string): string {
    let binary = '';
    for (const byte of encoder.encode(text)) {
        binary += String.fromCharCode(byte);
    }
    return btoa(binary);
}

function fromBase64(data: string): Uint8Array {
    const binary = atob(data);
    const bytes = new Uint8Array(binary.length);
    for (let i = 0; i < binary.length; i++) {
        bytes[i] = binary.charCodeAt(i);
    }
    return bytes;
}

/**
 * A real terminal (PTY) on the server. The SSH session lives in a queue worker; keystrokes
 * are posted to it (batched every 20 ms) and its output arrives over Reverb.
 */
export function InteractiveTerminal({
    serverUlid,
    serverName,
}: {
    serverUlid: string;
    serverName: string;
}) {
    const container = useRef<HTMLDivElement>(null);
    const term = useRef<Terminal | null>(null);
    const fit = useRef<FitAddon | null>(null);
    const session = useRef<string | null>(null);
    const pending = useRef('');
    const sending = useRef<Promise<unknown>>(Promise.resolve());
    const timers = useRef<number[]>([]);
    const [status, setStatus] = useState<Status>('idle');
    const [message, setMessage] = useState<string | null>(null);
    const [slow, setSlow] = useState(false);

    const send = useCallback((body: Record<string, unknown>) => {
        const id = session.current;
        if (!id) {
            return;
        }
        // One request at a time, so keystrokes arrive in order.
        sending.current = sending.current
            .then(() =>
                jsonRequest('POST', `/terminal-sessions/${id}/input`, body),
            )
            .catch((e: Error) => {
                if (/closed/i.test(e.message)) {
                    setStatus('ended');
                }
            });
    }, []);

    const stopTimers = () => {
        timers.current.forEach((t) => window.clearInterval(t));
        timers.current = [];
    };

    const finish = useCallback((reason: string | null) => {
        stopTimers();
        setStatus('ended');
        setMessage(reason);
        term.current?.write(
            `\r\n\x1b[90m[${reason ?? 'Session ended.'}]\x1b[0m\r\n`,
        );
        if (session.current) {
            liveEcho()?.leave(`terminal.${session.current}`);
        }
    }, []);

    const start = useCallback(async () => {
        if (!container.current) {
            return;
        }
        term.current?.dispose();
        const t = new Terminal({
            cursorBlink: true,
            fontFamily:
                'ui-monospace, SFMono-Regular, Menlo, Consolas, monospace',
            fontSize: 13,
            scrollback: 5000,
            theme: { background: '#0d1117' },
        });
        const f = new FitAddon();
        t.loadAddon(f);
        t.open(container.current);
        f.fit();
        term.current = t;
        fit.current = f;
        setStatus('starting');
        setMessage(null);
        setSlow(false);
        t.write(`\x1b[90mConnecting to ${serverName}…\x1b[0m\r\n`);

        const live = liveEcho();
        if (live === null) {
            finish(
                'The terminal needs live updates (Reverb), which are not set up on this panel.',
            );
            return;
        }

        let id: string;
        try {
            const res = await jsonRequest<{ session: string }>(
                'POST',
                `/servers/${serverUlid}/terminal-sessions`,
                {
                    cols: t.cols,
                    rows: t.rows,
                },
            );
            id = res.session;
        } catch (e) {
            finish((e as Error).message);
            return;
        }
        session.current = id;

        live.private(`terminal.${id}`)
            .subscribed(() => send({ t: 'a' }))
            .error(() =>
                finish('Could not subscribe to the terminal stream (Reverb).'),
            )
            .listen('.terminal.output', (e: OutputEvent) => {
                if (e.kind === 'output') {
                    t.write(fromBase64(e.data));
                } else if (e.kind === 'ready') {
                    setStatus('open');
                    setSlow(false);
                    t.focus();
                } else {
                    finish(e.message);
                }
            });

        // Keystrokes: batched every 20 ms.
        t.onData((data) => {
            pending.current += data;
        });
        timers.current.push(
            window.setInterval(() => {
                if (pending.current !== '') {
                    const chunk = pending.current;
                    pending.current = '';
                    send({ t: 'i', d: toBase64(chunk) });
                }
            }, 20),
            window.setInterval(() => send({ t: 'h' }), 30_000),
        );
        // No "ready" after 15 s: most likely no worker is listening on the terminals queue.
        window.setTimeout(() => setSlow(true), 15_000);
    }, [finish, send, serverName, serverUlid]);

    // Follow the panel's size.
    useEffect(() => {
        if (!container.current) {
            return;
        }
        let pendingResize: number | undefined;
        const observer = new ResizeObserver(() => {
            window.clearTimeout(pendingResize);
            pendingResize = window.setTimeout(() => {
                const t = term.current;
                if (!t || !fit.current) {
                    return;
                }
                fit.current.fit();
                send({ t: 'r', c: t.cols, r: t.rows });
            }, 150);
        });
        observer.observe(container.current);
        return () => observer.disconnect();
    }, [send]);

    // Close the session when leaving the page.
    useEffect(
        () => () => {
            stopTimers();
            if (session.current) {
                void jsonRequest(
                    'DELETE',
                    `/terminal-sessions/${session.current}`,
                ).catch(() => undefined);
                liveEcho()?.leave(`terminal.${session.current}`);
            }
            term.current?.dispose();
        },
        [],
    );

    const close = () => {
        if (session.current) {
            void jsonRequest(
                'DELETE',
                `/terminal-sessions/${session.current}`,
            ).catch(() => undefined);
        }
    };

    return (
        <section
            aria-label="Interactive terminal"
            className="overflow-hidden rounded-xl border bg-[#0d1117] shadow-2xs"
        >
            <div className="flex flex-wrap items-center gap-2 border-b border-white/10 px-3 py-2 text-xs text-slate-400">
                <span
                    className={`size-2 rounded-full ${status === 'open' ? 'bg-emerald-400' : status === 'starting' ? 'bg-amber-400' : 'bg-slate-500'}`}
                    aria-hidden="true"
                />
                <span>
                    {status === 'idle' && 'Not connected'}
                    {status === 'starting' && 'Connecting…'}
                    {status === 'open' && `root@${serverName}`}
                    {status === 'ended' && (message ?? 'Session ended')}
                </span>
                <span className="ml-auto flex gap-2">
                    {status === 'open' || status === 'starting' ? (
                        <Button
                            size="sm"
                            variant="ghost"
                            className="h-7 text-slate-300 hover:bg-white/10 hover:text-white"
                            onClick={close}
                        >
                            <Power className="mr-1 size-3.5" />
                            Disconnect
                        </Button>
                    ) : (
                        <Button
                            size="sm"
                            variant="ghost"
                            className="h-7 text-slate-300 hover:bg-white/10 hover:text-white"
                            onClick={() => void start()}
                        >
                            <RotateCcw className="mr-1 size-3.5" />
                            {status === 'idle' ? 'Connect' : 'Reconnect'}
                        </Button>
                    )}
                </span>
            </div>
            {slow && status === 'starting' ? (
                <p className="border-b border-white/10 px-3 py-2 text-xs text-amber-300">
                    Still waiting. Terminals need a queue worker on the
                    &quot;terminals&quot; queue (Horizon&apos;s
                    supervisor-terminals) and Reverb. Command mode works without
                    them.
                </p>
            ) : null}
            <div ref={container} className="h-[32rem] w-full p-2" />
        </section>
    );
}
