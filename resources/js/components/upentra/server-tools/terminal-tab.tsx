import {
    type FormEvent,
    type KeyboardEvent,
    useEffect,
    useRef,
    useState,
} from 'react';
import { jsonRequest } from '@/lib/json-request';

type Result = {
    output: string;
    exitCode: number;
    cwd: string;
    truncated: boolean;
    timedOut: boolean;
};

type Line = { kind: 'cmd' | 'out' | 'err' | 'note'; text: string };

/**
 * A command terminal: one command at a time, the directory carries over between commands.
 * Not a PTY — full-screen and interactive programs don't work.
 */
export function TerminalTab({
    serverUlid,
    serverName,
    initialCwd,
}: {
    serverUlid: string;
    serverName: string;
    initialCwd: string;
}) {
    const [cwd, setCwd] = useState(initialCwd);
    const [lines, setLines] = useState<Line[]>([
        {
            kind: 'note',
            text: `Connected to ${serverName} as root. Commands run one at a time (120 s limit); cd carries over. Interactive programs (vim, top, prompts) are not supported.`,
        },
    ]);
    const [command, setCommand] = useState('');
    const [history, setHistory] = useState<string[]>([]);
    const [cursor, setCursor] = useState<number | null>(null);
    const [running, setRunning] = useState(false);
    const screen = useRef<HTMLDivElement>(null);
    const input = useRef<HTMLInputElement>(null);

    useEffect(() => {
        screen.current?.scrollTo({ top: screen.current.scrollHeight });
    }, [lines]);

    const run = async (e: FormEvent) => {
        e.preventDefault();
        const cmd = command.trim();
        if (cmd === '' || running) {
            return;
        }
        if (cmd === 'clear') {
            setLines([]);
            setCommand('');
            return;
        }
        setLines((l) => [...l, { kind: 'cmd', text: `${cwd} # ${cmd}` }]);
        setHistory((h) => [...h.filter((x) => x !== cmd), cmd].slice(-100));
        setCursor(null);
        setCommand('');
        setRunning(true);
        try {
            const r = await jsonRequest<Result>(
                'POST',
                `/servers/${serverUlid}/tools/terminal`,
                { command: cmd },
            );
            setCwd(r.cwd);
            setLines((l) => [
                ...l,
                ...(r.output !== ''
                    ? [{ kind: 'out' as const, text: r.output }]
                    : []),
                ...(r.truncated
                    ? [
                          {
                              kind: 'note' as const,
                              text: '(output cut to the last 256 KB)',
                          },
                      ]
                    : []),
                ...(r.timedOut
                    ? [{ kind: 'err' as const, text: '(stopped after 120 s)' }]
                    : []),
                ...(r.exitCode !== 0
                    ? [{ kind: 'err' as const, text: `exit ${r.exitCode}` }]
                    : []),
            ]);
        } catch (err) {
            setLines((l) => [
                ...l,
                { kind: 'err', text: (err as Error).message },
            ]);
        } finally {
            setRunning(false);
            input.current?.focus();
        }
    };

    const onKey = (e: KeyboardEvent<HTMLInputElement>) => {
        if (e.key === 'ArrowUp' && history.length > 0) {
            e.preventDefault();
            const next =
                cursor === null ? history.length - 1 : Math.max(0, cursor - 1);
            setCursor(next);
            setCommand(history[next]);
        } else if (e.key === 'ArrowDown' && cursor !== null) {
            e.preventDefault();
            const next = cursor + 1;
            if (next >= history.length) {
                setCursor(null);
                setCommand('');
            } else {
                setCursor(next);
                setCommand(history[next]);
            }
        } else if (e.key === 'l' && e.ctrlKey) {
            e.preventDefault();
            setLines([]);
        }
    };

    return (
        <section
            aria-label="Terminal"
            className="overflow-hidden rounded-xl border bg-[#0d1117] text-slate-200 shadow-2xs"
            onClick={() => input.current?.focus()}
        >
            <div
                ref={screen}
                role="log"
                aria-live="polite"
                className="h-[30rem] overflow-y-auto p-4 font-mono text-xs leading-relaxed"
            >
                {lines.map((l, i) => (
                    <pre
                        key={i}
                        className={`break-words whitespace-pre-wrap ${
                            l.kind === 'cmd'
                                ? 'text-emerald-400'
                                : l.kind === 'err'
                                  ? 'text-red-400'
                                  : l.kind === 'note'
                                    ? 'text-slate-500'
                                    : ''
                        }`}
                    >
                        {l.text}
                    </pre>
                ))}
                {running ? (
                    <pre className="text-slate-500">running…</pre>
                ) : null}
            </div>
            <form
                onSubmit={run}
                className="flex items-center gap-2 border-t border-white/10 px-4 py-2 font-mono text-xs"
            >
                <span className="shrink-0 text-emerald-400">{cwd} #</span>
                <input
                    ref={input}
                    value={command}
                    onChange={(e) => setCommand(e.target.value)}
                    onKeyDown={onKey}
                    disabled={running}
                    autoFocus
                    spellCheck={false}
                    autoComplete="off"
                    aria-label="Command"
                    className="flex-1 bg-transparent text-slate-100 outline-none"
                />
            </form>
        </section>
    );
}
