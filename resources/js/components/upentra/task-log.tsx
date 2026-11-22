import { useEffect, useRef } from 'react';

const MARKER = '::step:: ';

/**
 * Live output of a server task. Sticks to the bottom while new output arrives,
 * unless the reader has scrolled up. `::step:: x` markers become small headings.
 */
export function TaskLog({
    title,
    output,
    live,
}: {
    title: string;
    output: string;
    live: boolean;
}) {
    const scroller = useRef<HTMLDivElement>(null);
    const pinned = useRef(true);

    useEffect(() => {
        const el = scroller.current;
        if (el && pinned.current) {
            el.scrollTop = el.scrollHeight;
        }
    }, [output]);

    const lines = output.split('\n');

    return (
        <section
            aria-label={`${title} output`}
            className="overflow-hidden rounded-lg border bg-graphite text-[#d9dfe4]"
        >
            <div
                ref={scroller}
                onScroll={(event) => {
                    const el = event.currentTarget;
                    pinned.current =
                        el.scrollHeight - el.scrollTop - el.clientHeight < 24;
                }}
                className="max-h-[28rem] overflow-y-auto p-4"
            >
                {output === '' ? (
                    <p className="font-mono text-xs text-[#9aa5b1]">
                        {live ? 'Waiting for output…' : 'No output.'}
                    </p>
                ) : (
                    <pre className="font-mono text-xs leading-relaxed break-words whitespace-pre-wrap">
                        {lines.map((line, index) =>
                            line.startsWith(MARKER) ? (
                                <span
                                    key={index}
                                    data-step-marker
                                    className="mt-2 block font-semibold text-white first:mt-0"
                                >
                                    {line.slice(MARKER.length)}
                                </span>
                            ) : (
                                <span key={index} className="block">
                                    {line}
                                </span>
                            ),
                        )}
                    </pre>
                )}
            </div>
        </section>
    );
}
