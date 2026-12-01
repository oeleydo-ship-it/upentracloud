import { Check, Copy, Download, Search } from 'lucide-react';
import { Fragment, useEffect, useMemo, useRef, useState } from 'react';
import { DeploymentTrack } from '@/components/upentra/deployment-track';
import { useClipboard } from '@/hooks/use-clipboard';
import { STAGE_LABELS } from '@/types/apps';
import type { DeploymentStageRow, StageName } from '@/types/apps';

/** The stage worth looking at: the one that failed, else the one running, else the last that ran. */
function focusStage(stages: DeploymentStageRow[]): StageName {
    const failed = stages.find((s) => s.status === 'failed');
    const running = stages.find((s) => s.status === 'running');
    const ran = [...stages].reverse().find((s) => s.status === 'done');

    return (failed ?? running ?? ran ?? stages[0]).stage;
}

/** `line` with every case-insensitive occurrence of `query` wrapped in <mark>. */
function highlight(line: string, query: string) {
    const lower = line.toLowerCase();
    const needle = query.toLowerCase();
    const parts: Array<{ text: string; hit: boolean }> = [];
    let from = 0;
    let at = lower.indexOf(needle, from);
    while (at !== -1) {
        parts.push({ text: line.slice(from, at), hit: false });
        parts.push({ text: line.slice(at, at + needle.length), hit: true });
        from = at + needle.length;
        at = lower.indexOf(needle, from);
    }
    parts.push({ text: line.slice(from), hit: false });

    return parts.map((p, i) =>
        p.hit ? (
            <mark key={i} className="rounded-sm bg-amber-300 px-0.5 text-black">
                {p.text}
            </mark>
        ) : (
            <Fragment key={i}>{p.text}</Fragment>
        ),
    );
}

/**
 * A deployment's track with each station's output underneath. Follows the live stage
 * until the reader picks a station on the track; the log sticks to the bottom unless scrolled up.
 * Search keeps only matching lines of the shown step; copy takes that step's output;
 * download (when `downloadHref` is given) gets every step as one file.
 */
export function DeploymentLog({
    stages,
    live,
    downloadHref,
}: {
    stages: DeploymentStageRow[];
    /** Output received over the websocket since `stages` was loaded, by stage. */
    live: Partial<Record<StageName, string>>;
    downloadHref?: string;
}) {
    const [picked, setPicked] = useState<StageName | null>(null);
    const [query, setQuery] = useState('');
    const [copied, copy] = useClipboard();
    const selected = picked ?? focusStage(stages);
    const row = stages.find((s) => s.stage === selected) ?? stages[0];
    const output = row.output + (live[row.stage] ?? '');
    const label = STAGE_LABELS[row.stage];
    const needle = query.trim();

    const matches = useMemo(
        () =>
            needle === ''
                ? []
                : output
                      .split('\n')
                      .map((text, index) => ({ text, number: index + 1 }))
                      .filter((l) =>
                          l.text.toLowerCase().includes(needle.toLowerCase()),
                      ),
        [output, needle],
    );

    const scroller = useRef<HTMLDivElement>(null);
    const pinned = useRef(true);
    useEffect(() => {
        const el = scroller.current;
        if (el && pinned.current && needle === '') {
            el.scrollTop = el.scrollHeight;
        }
    }, [output, selected, needle]);

    return (
        <div className="flex flex-col gap-4">
            <DeploymentTrack
                stages={stages.map((s) => ({
                    key: s.stage,
                    label: STAGE_LABELS[s.stage],
                    status: s.status,
                }))}
                selectedKey={selected}
                onSelect={(key) => {
                    pinned.current = true;
                    setPicked(key as StageName);
                }}
            />
            <section
                aria-label={`${label} output`}
                className="overflow-hidden rounded-lg border bg-graphite text-[#d9dfe4]"
            >
                <div className="flex flex-wrap items-center gap-2 border-b border-white/10 px-3 py-2">
                    <div className="relative min-w-[180px] flex-1">
                        <Search className="pointer-events-none absolute top-1/2 left-2 size-3.5 -translate-y-1/2 text-[#9aa5b1]" />
                        <input
                            type="search"
                            value={query}
                            onChange={(e) => setQuery(e.target.value)}
                            placeholder={`Search ${label.toLowerCase()} output`}
                            aria-label="Search the log"
                            className="h-7 w-full rounded border border-white/15 bg-white/5 pr-2 pl-7 font-mono text-xs text-[#d9dfe4] placeholder:text-[#7d8894] focus:border-white/40 focus:outline-none"
                        />
                    </div>
                    {needle !== '' ? (
                        <span
                            className="text-xs text-[#9aa5b1]"
                            aria-live="polite"
                        >
                            {matches.length} matching line
                            {matches.length === 1 ? '' : 's'}
                        </span>
                    ) : null}
                    <button
                        type="button"
                        onClick={() => void copy(output)}
                        disabled={output === ''}
                        className="inline-flex h-7 items-center gap-1.5 rounded border border-white/15 px-2 text-xs hover:bg-white/10 disabled:opacity-40"
                    >
                        {copied === output && output !== '' ? (
                            <Check className="size-3.5" />
                        ) : (
                            <Copy className="size-3.5" />
                        )}
                        Copy
                    </button>
                    {downloadHref ? (
                        <a
                            href={downloadHref}
                            className="inline-flex h-7 items-center gap-1.5 rounded border border-white/15 px-2 text-xs hover:bg-white/10"
                        >
                            <Download className="size-3.5" />
                            Download
                        </a>
                    ) : null}
                </div>
                <div
                    ref={scroller}
                    onScroll={(event) => {
                        const el = event.currentTarget;
                        pinned.current =
                            el.scrollHeight - el.scrollTop - el.clientHeight <
                            24;
                    }}
                    className="max-h-[28rem] min-h-40 overflow-y-auto p-4"
                >
                    {row.status === 'skipped' ? (
                        <p className="font-mono text-xs text-[#9aa5b1]">
                            Nothing to do for this app, so this step was
                            skipped.
                        </p>
                    ) : output === '' ? (
                        <p className="font-mono text-xs text-[#9aa5b1]">
                            {row.status === 'running'
                                ? 'Waiting for output…'
                                : row.status === 'pending'
                                  ? "This step hasn't started."
                                  : 'No output.'}
                        </p>
                    ) : needle !== '' ? (
                        matches.length === 0 ? (
                            <p className="font-mono text-xs text-[#9aa5b1]">
                                No lines match “{needle}”.
                            </p>
                        ) : (
                            <pre className="font-mono text-xs leading-relaxed break-words whitespace-pre-wrap">
                                {matches.map((l) => (
                                    <div key={l.number}>
                                        <span className="mr-3 inline-block w-10 text-right text-[#7d8894] select-none">
                                            {l.number}
                                        </span>
                                        {highlight(l.text, needle)}
                                    </div>
                                ))}
                            </pre>
                        )
                    ) : (
                        <pre className="font-mono text-xs leading-relaxed break-words whitespace-pre-wrap">
                            {output}
                        </pre>
                    )}
                </div>
            </section>
        </div>
    );
}
