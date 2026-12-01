import { Head, Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { useState } from 'react';
import { DockerTab } from '@/components/upentra/server-tools/docker-tab';
import { FilesTab } from '@/components/upentra/server-tools/files-tab';
import { PhpTab } from '@/components/upentra/server-tools/php-tab';
import { InteractiveTerminal } from '@/components/upentra/server-tools/interactive-terminal';
import { TerminalTab } from '@/components/upentra/server-tools/terminal-tab';
import { cn } from '@/lib/utils';

type Tab = 'files' | 'terminal' | 'php' | 'docker';

export default function ServerTools({
    server,
    can,
    roots,
    terminalCwd,
    phpSettings,
    phpExtensions,
    tab: initialTab,
}: {
    server: { ulid: string; name: string; ipv4: string | null; ready: boolean };
    can: { manage: boolean; operate: boolean };
    roots: Array<{ path: string; writable: boolean }>;
    terminalCwd: string | null;
    phpSettings: string[];
    phpExtensions: string[];
    tab: string;
}) {
    const tabs: Array<{ key: Tab; label: string; show: boolean }> = [
        { key: 'files', label: 'Files', show: can.manage },
        { key: 'terminal', label: 'Terminal', show: can.manage },
        { key: 'php', label: 'PHP', show: true },
        { key: 'docker', label: 'Docker', show: true },
    ];
    const visible = tabs.filter((t) => t.show);
    const [tab, setTab] = useState<Tab>(
        (visible.find((t) => t.key === initialTab)?.key ??
            visible[0].key) as Tab,
    );

    const [terminalMode, setTerminalMode] = useState<'interactive' | 'command'>(
        'interactive',
    );

    const change = (next: Tab) => {
        setTab(next);
        const url = new URL(window.location.href);
        url.searchParams.set('tab', next);
        window.history.replaceState(window.history.state, '', url);
    };

    return (
        <>
            <Head title={`${server.name} · Tools`} />
            <div className="mx-auto flex w-full max-w-[1300px] flex-1 flex-col gap-5 p-6 lg:p-10">
                <header>
                    <Link
                        href={`/servers/${server.ulid}`}
                        className="inline-flex items-center gap-1 text-xs text-muted-foreground hover:text-foreground"
                    >
                        <ArrowLeft className="size-3.5" />
                        {server.name}
                    </Link>
                    <h1 className="mt-1 text-2xl font-bold tracking-tight">
                        Server tools
                    </h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        Files, a command terminal, PHP and Docker on{' '}
                        {server.name}
                        {server.ipv4 ? ` (${server.ipv4})` : ''}. Every change
                        is recorded in the activity log.
                    </p>
                </header>

                {!server.ready ? (
                    <p className="rounded-md border border-amber-500/30 bg-amber-500/5 p-3 text-sm">
                        {server.name} is not ready, so the tools can&apos;t
                        reach it.
                    </p>
                ) : null}

                <div
                    role="tablist"
                    aria-label="Tools"
                    className="flex gap-2 border-b"
                >
                    {visible.map((t) => (
                        <button
                            key={t.key}
                            type="button"
                            role="tab"
                            aria-selected={tab === t.key}
                            onClick={() => change(t.key)}
                            className={cn(
                                '-mb-px border-b-2 border-transparent px-3 py-2.5 text-sm font-medium text-muted-foreground hover:text-foreground',
                                tab === t.key && 'border-primary text-primary',
                            )}
                        >
                            {t.label}
                        </button>
                    ))}
                </div>

                {server.ready ? (
                    <div role="tabpanel">
                        {tab === 'files' && can.manage ? (
                            <FilesTab serverUlid={server.ulid} roots={roots} />
                        ) : null}
                        {tab === 'terminal' && can.manage ? (
                            <div className="flex flex-col gap-3">
                                <div
                                    role="group"
                                    aria-label="Terminal mode"
                                    className="flex w-fit rounded-md border bg-card p-0.5 text-xs"
                                >
                                    {(
                                        [
                                            [
                                                'interactive',
                                                'Interactive (PTY)',
                                            ],
                                            ['command', 'Command mode'],
                                        ] as const
                                    ).map(([key, label]) => (
                                        <button
                                            key={key}
                                            type="button"
                                            aria-pressed={terminalMode === key}
                                            onClick={() => setTerminalMode(key)}
                                            className={cn(
                                                'rounded px-3 py-1 text-muted-foreground',
                                                terminalMode === key &&
                                                    'bg-primary text-primary-foreground',
                                            )}
                                        >
                                            {label}
                                        </button>
                                    ))}
                                </div>
                                {terminalMode === 'interactive' ? (
                                    <InteractiveTerminal
                                        serverUlid={server.ulid}
                                        serverName={server.name}
                                    />
                                ) : (
                                    <TerminalTab
                                        serverUlid={server.ulid}
                                        serverName={server.name}
                                        initialCwd={terminalCwd ?? '/root'}
                                    />
                                )}
                            </div>
                        ) : null}
                        {tab === 'php' ? (
                            <PhpTab
                                serverUlid={server.ulid}
                                settingKeys={phpSettings}
                                allowedExtensions={phpExtensions}
                                canManage={can.manage}
                            />
                        ) : null}
                        {tab === 'docker' ? (
                            <DockerTab
                                serverUlid={server.ulid}
                                canManage={can.manage}
                                canOperate={can.operate}
                            />
                        ) : null}
                    </div>
                ) : null}
            </div>
        </>
    );
}

ServerTools.layout = {
    breadcrumbs: [
        { title: 'Servers', href: '/servers' },
        { title: 'Tools', href: '#' },
    ],
};
