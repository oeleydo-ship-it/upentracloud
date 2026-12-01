import {
    ArrowUp,
    Download,
    File,
    FilePlus,
    Folder,
    FolderPlus,
    Link2,
    Pencil,
    RefreshCw,
    Trash2,
    Upload,
} from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { jsonRequest } from '@/lib/json-request';

type Entry = {
    name: string;
    type: 'dir' | 'file' | 'link' | 'other';
    size: number;
    modified: number;
    mode: string;
    owner: string;
};
type Listing = {
    path: string;
    writable: boolean;
    entries: Entry[];
    truncated: boolean;
};
type Opened = {
    path: string;
    content: string | null;
    size: number;
    binary: boolean;
    writable: boolean;
};

function size(n: number): string {
    if (n < 1024) {
        return `${n} B`;
    }
    if (n < 1024 * 1024) {
        return `${(n / 1024).toFixed(1)} KB`;
    }
    return `${(n / 1024 / 1024).toFixed(1)} MB`;
}

const join = (dir: string, name: string) =>
    `${dir === '/' ? '' : dir.replace(/\/$/, '')}/${name}`;

export function FilesTab({
    serverUlid,
    roots,
}: {
    serverUlid: string;
    roots: Array<{ path: string; writable: boolean }>;
}) {
    const base = `/servers/${serverUlid}/tools/files`;
    const [path, setPath] = useState(roots[0]?.path ?? '/home/upentra');
    const [typed, setTyped] = useState(path);
    const [listing, setListing] = useState<Listing | null>(null);
    const [opened, setOpened] = useState<Opened | null>(null);
    const [draft, setDraft] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const upload = useRef<HTMLInputElement>(null);

    const load = useCallback(
        (target: string) => {
            setBusy(true);
            setError(null);
            jsonRequest<Listing>(
                'GET',
                `${base}?path=${encodeURIComponent(target)}`,
            )
                .then((l) => {
                    setListing(l);
                    setPath(l.path);
                    setTyped(l.path);
                })
                .catch((e: Error) => setError(e.message))
                .finally(() => setBusy(false));
        },
        [base],
    );

    useEffect(() => {
        load(path);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const act = async (fn: () => Promise<unknown>, reload = true) => {
        setError(null);
        setBusy(true);
        try {
            await fn();
            if (reload) {
                load(path);
            }
        } catch (e) {
            setError((e as Error).message);
        } finally {
            setBusy(false);
        }
    };

    const open = (entry: Entry) => {
        const target = join(path, entry.name);
        if (entry.type === 'dir' || entry.type === 'link') {
            // Links are resolved on the server: folders open, files fall back below.
            jsonRequest<Listing>(
                'GET',
                `${base}?path=${encodeURIComponent(target)}`,
            )
                .then((l) => {
                    setListing(l);
                    setPath(l.path);
                    setTyped(l.path);
                    setError(null);
                })
                .catch(() => openFile(target));
            return;
        }
        openFile(target);
    };

    const openFile = (target: string) => {
        setError(null);
        jsonRequest<Opened>(
            'GET',
            `${base}/read?path=${encodeURIComponent(target)}`,
        )
            .then((f) => {
                setOpened(f);
                setDraft(f.content ?? '');
            })
            .catch((e: Error) => setError(e.message));
    };

    const parent = path.split('/').slice(0, -1).join('/') || '/';
    const writable = listing?.writable ?? false;

    return (
        <div className="flex flex-col gap-4">
            <div className="flex flex-wrap items-center gap-2">
                <div
                    role="group"
                    aria-label="Roots"
                    className="flex flex-wrap gap-1.5"
                >
                    {roots.map((r) => (
                        <button
                            key={r.path}
                            type="button"
                            onClick={() => load(r.path)}
                            className="rounded-full border px-3 py-1 font-mono text-xs hover:border-primary/40"
                            title={r.writable ? 'Read and write' : 'Read-only'}
                        >
                            {r.path}
                            {r.writable ? '' : ' (read-only)'}
                        </button>
                    ))}
                </div>
            </div>

            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    load(typed);
                }}
                className="flex flex-wrap items-center gap-2"
            >
                <Button
                    type="button"
                    variant="outline"
                    size="icon"
                    className="size-9"
                    onClick={() => load(parent)}
                    aria-label="Up one folder"
                >
                    <ArrowUp className="size-4" />
                </Button>
                <Input
                    value={typed}
                    onChange={(e) => setTyped(e.target.value)}
                    aria-label="Path"
                    className="h-9 min-w-[260px] flex-1 font-mono text-sm"
                />
                <Button type="submit" variant="outline" disabled={busy}>
                    <RefreshCw
                        className={`mr-1.5 size-3.5 ${busy ? 'animate-spin' : ''}`}
                    />
                    Open
                </Button>
                {writable ? (
                    <>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => {
                                const name = window.prompt('New file name');
                                if (name) {
                                    void act(() =>
                                        jsonRequest('PUT', base, {
                                            path: join(path, name),
                                            content: '',
                                        }),
                                    );
                                }
                            }}
                        >
                            <FilePlus className="mr-1.5 size-3.5" />
                            File
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => {
                                const name = window.prompt('New folder name');
                                if (name) {
                                    void act(() =>
                                        jsonRequest(
                                            'POST',
                                            `${base}/directory`,
                                            { path: join(path, name) },
                                        ),
                                    );
                                }
                            }}
                        >
                            <FolderPlus className="mr-1.5 size-3.5" />
                            Folder
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => upload.current?.click()}
                        >
                            <Upload className="mr-1.5 size-3.5" />
                            Upload
                        </Button>
                        <input
                            ref={upload}
                            type="file"
                            className="hidden"
                            onChange={(e) => {
                                const file = e.target.files?.[0];
                                e.target.value = '';
                                if (!file) {
                                    return;
                                }
                                const form = new FormData();
                                form.append('directory', path);
                                form.append('file', file);
                                void act(() =>
                                    jsonRequest('POST', `${base}/upload`, form),
                                );
                            }}
                        />
                    </>
                ) : null}
            </form>

            {error ? (
                <p
                    role="alert"
                    className="rounded-md border border-destructive/30 bg-destructive/5 p-3 text-sm text-destructive"
                >
                    {error}
                </p>
            ) : null}

            {listing ? (
                <div className="overflow-x-auto rounded-xl border bg-card shadow-2xs">
                    <table className="w-full text-sm">
                        <thead className="border-b bg-muted/30 text-left text-xs text-muted-foreground">
                            <tr>
                                <th className="px-4 py-2 font-medium">Name</th>
                                <th className="px-4 py-2 text-right font-medium">
                                    Size
                                </th>
                                <th className="px-4 py-2 font-medium">
                                    Modified
                                </th>
                                <th className="px-4 py-2 font-medium">Mode</th>
                                <th className="px-4 py-2 font-medium">Owner</th>
                                <th className="px-4 py-2 text-right font-medium">
                                    Actions
                                </th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {listing.entries.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={6}
                                        className="px-4 py-6 text-center text-muted-foreground"
                                    >
                                        Empty folder.
                                    </td>
                                </tr>
                            ) : null}
                            {listing.entries.map((e) => {
                                const Icon =
                                    e.type === 'dir'
                                        ? Folder
                                        : e.type === 'link'
                                          ? Link2
                                          : File;
                                const target = join(path, e.name);
                                return (
                                    <tr
                                        key={e.name}
                                        className="hover:bg-muted/30"
                                    >
                                        <td className="px-4 py-1.5">
                                            <button
                                                type="button"
                                                onClick={() => open(e)}
                                                className="inline-flex items-center gap-2 text-left hover:text-primary hover:underline"
                                            >
                                                <Icon
                                                    className={`size-4 shrink-0 ${e.type === 'dir' ? 'text-primary' : 'text-muted-foreground'}`}
                                                />
                                                <span className="font-mono">
                                                    {e.name}
                                                </span>
                                            </button>
                                        </td>
                                        <td className="px-4 py-1.5 text-right text-xs tabular-nums">
                                            {e.type === 'dir'
                                                ? '—'
                                                : size(e.size)}
                                        </td>
                                        <td className="px-4 py-1.5 text-xs text-muted-foreground">
                                            {new Date(
                                                e.modified * 1000,
                                            ).toLocaleString()}
                                        </td>
                                        <td className="px-4 py-1.5 font-mono text-xs">
                                            {e.mode}
                                        </td>
                                        <td className="px-4 py-1.5 text-xs">
                                            {e.owner}
                                        </td>
                                        <td className="px-4 py-1.5">
                                            <div className="flex justify-end gap-1">
                                                {e.type === 'file' ? (
                                                    <Button
                                                        variant="ghost"
                                                        size="icon"
                                                        className="size-7"
                                                        asChild
                                                    >
                                                        <a
                                                            href={`${base}/download?path=${encodeURIComponent(target)}`}
                                                            aria-label={`Download ${e.name}`}
                                                        >
                                                            <Download className="size-3.5" />
                                                        </a>
                                                    </Button>
                                                ) : null}
                                                {writable ? (
                                                    <>
                                                        <Button
                                                            variant="ghost"
                                                            size="icon"
                                                            className="size-7"
                                                            aria-label={`Rename ${e.name}`}
                                                            onClick={() => {
                                                                const to =
                                                                    window.prompt(
                                                                        'Rename or move to',
                                                                        target,
                                                                    );
                                                                if (
                                                                    to &&
                                                                    to !==
                                                                        target
                                                                ) {
                                                                    void act(
                                                                        () =>
                                                                            jsonRequest(
                                                                                'POST',
                                                                                `${base}/move`,
                                                                                {
                                                                                    from: target,
                                                                                    to,
                                                                                },
                                                                            ),
                                                                    );
                                                                }
                                                            }}
                                                        >
                                                            <Pencil className="size-3.5" />
                                                        </Button>
                                                        <Button
                                                            variant="ghost"
                                                            size="icon"
                                                            className="size-7 text-destructive"
                                                            aria-label={`Delete ${e.name}`}
                                                            onClick={() => {
                                                                const folder =
                                                                    e.type ===
                                                                    'dir';
                                                                if (
                                                                    window.confirm(
                                                                        folder
                                                                            ? `Delete the folder ${target} and everything in it? This can't be undone.`
                                                                            : `Delete ${target}? This can't be undone.`,
                                                                    )
                                                                ) {
                                                                    void act(
                                                                        () =>
                                                                            jsonRequest(
                                                                                'DELETE',
                                                                                base,
                                                                                {
                                                                                    path: target,
                                                                                    recursive:
                                                                                        folder,
                                                                                },
                                                                            ),
                                                                    );
                                                                }
                                                            }}
                                                        >
                                                            <Trash2 className="size-3.5" />
                                                        </Button>
                                                    </>
                                                ) : null}
                                            </div>
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                    {listing.truncated ? (
                        <p className="border-t px-4 py-2 text-xs text-muted-foreground">
                            Showing the first 1,000 entries.
                        </p>
                    ) : null}
                </div>
            ) : null}

            {opened ? (
                <section
                    aria-label="File editor"
                    className="rounded-xl border bg-card shadow-2xs"
                >
                    <div className="flex flex-wrap items-center justify-between gap-2 border-b px-4 py-2">
                        <span className="font-mono text-sm">{opened.path}</span>
                        <div className="flex gap-2">
                            {opened.content !== null && opened.writable ? (
                                <Button
                                    size="sm"
                                    disabled={busy || draft === opened.content}
                                    onClick={() =>
                                        void act(async () => {
                                            await jsonRequest('PUT', base, {
                                                path: opened.path,
                                                content: draft,
                                            });
                                            setOpened({
                                                ...opened,
                                                content: draft,
                                            });
                                        })
                                    }
                                >
                                    Save
                                </Button>
                            ) : null}
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() => setOpened(null)}
                            >
                                Close
                            </Button>
                        </div>
                    </div>
                    {opened.content === null ? (
                        <p className="p-4 text-sm text-muted-foreground">
                            {opened.binary
                                ? 'This is a binary file. Download it instead.'
                                : `This file is ${size(opened.size)}; files over 1 MB can only be downloaded.`}
                        </p>
                    ) : (
                        <textarea
                            value={draft}
                            onChange={(e) => setDraft(e.target.value)}
                            readOnly={!opened.writable}
                            spellCheck={false}
                            aria-label={`Contents of ${opened.path}`}
                            className="h-[28rem] w-full resize-y bg-graphite p-4 font-mono text-xs leading-relaxed text-[#d9dfe4] focus:outline-none"
                        />
                    )}
                </section>
            ) : null}
        </div>
    );
}
