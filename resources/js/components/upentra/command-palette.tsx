import { router, usePage } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { cn } from '@/lib/utils';

type Command = {
    id: string;
    label: string;
    hint: string;
    href: string;
};

function useCommands(): Command[] {
    const { currentTeam, isSuperAdmin } = usePage().props;

    return useMemo(() => {
        const commands: Command[] = [
            {
                id: 'dashboard',
                label: 'Dashboard',
                hint: 'Go to',
                href: '/dashboard',
            },
            {
                id: 'servers',
                label: 'Servers',
                hint: 'Go to',
                href: '/servers',
            },
            {
                id: 'add-server',
                label: 'Add server',
                hint: 'Servers',
                href: '/servers/create',
            },
            {
                id: 'team-settings',
                label: 'Team settings',
                hint: 'Members and invitations',
                href: currentTeam
                    ? `/teams/${currentTeam.ulid}/settings`
                    : '/dashboard',
            },
            {
                id: 'create-team',
                label: 'Create team',
                hint: 'Teams',
                href: '/teams/create',
            },
            {
                id: 'api-tokens',
                label: 'API tokens',
                hint: 'Settings',
                href: '/settings/api-tokens',
            },
            {
                id: 'profile',
                label: 'Profile',
                hint: 'Settings',
                href: '/settings/profile',
            },
        ];

        if (isSuperAdmin) {
            commands.push({
                id: 'admin-settings',
                label: 'Platform settings',
                hint: 'Super admin',
                href: '/admin/settings',
            });
        }

        return commands;
    }, [currentTeam, isSuperAdmin]);
}

/** Opens with ⌘K / Ctrl+K. Arrow keys move, Enter goes. */
export function CommandPalette({
    open,
    onOpenChange,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const commands = useCommands();
    const [query, setQuery] = useState('');
    const [active, setActive] = useState(0);

    useEffect(() => {
        const onKeyDown = (event: KeyboardEvent) => {
            if (
                (event.metaKey || event.ctrlKey) &&
                event.key.toLowerCase() === 'k'
            ) {
                event.preventDefault();
                onOpenChange(!open);
            }
        };

        window.addEventListener('keydown', onKeyDown);

        return () => window.removeEventListener('keydown', onKeyDown);
    }, [open, onOpenChange]);

    const results = commands.filter((command) =>
        command.label.toLowerCase().includes(query.trim().toLowerCase()),
    );

    const go = (command: Command | undefined) => {
        if (!command) {
            return;
        }

        onOpenChange(false);
        setQuery('');
        router.visit(command.href);
    };

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                onOpenChange(next);
                setQuery('');
                setActive(0);
            }}
        >
            <DialogContent className="top-[20%] translate-y-0 gap-0 overflow-hidden p-0 sm:max-w-lg">
                <DialogTitle className="sr-only">Jump to</DialogTitle>
                <DialogDescription className="sr-only">
                    Type to filter, use the arrow keys to choose and press
                    Enter.
                </DialogDescription>
                <div className="flex items-center gap-2 border-b px-3">
                    <Search
                        className="size-4 text-muted-foreground"
                        aria-hidden="true"
                    />
                    <input
                        autoFocus
                        value={query}
                        onChange={(event) => {
                            setQuery(event.target.value);
                            setActive(0);
                        }}
                        onKeyDown={(event) => {
                            if (event.key === 'ArrowDown') {
                                event.preventDefault();
                                setActive((i) =>
                                    Math.min(i + 1, results.length - 1),
                                );
                            } else if (event.key === 'ArrowUp') {
                                event.preventDefault();
                                setActive((i) => Math.max(i - 1, 0));
                            } else if (event.key === 'Enter') {
                                event.preventDefault();
                                go(results[active]);
                            }
                        }}
                        placeholder="Jump to…"
                        aria-label="Jump to"
                        aria-controls="command-results"
                        className="h-12 flex-1 bg-transparent text-[15px] outline-none placeholder:text-muted-foreground"
                    />
                </div>
                <ul
                    id="command-results"
                    role="listbox"
                    className="max-h-80 overflow-y-auto p-1.5"
                >
                    {results.length === 0 ? (
                        <li className="px-3 py-6 text-center text-muted-foreground">
                            Nothing matches “{query}”.
                        </li>
                    ) : (
                        results.map((command, index) => (
                            <li
                                key={command.id}
                                role="option"
                                aria-selected={index === active}
                                onMouseEnter={() => setActive(index)}
                                onClick={() => go(command)}
                                className={cn(
                                    'flex cursor-pointer items-center justify-between rounded-md px-3 py-2',
                                    index === active && 'bg-accent',
                                )}
                            >
                                <span>{command.label}</span>
                                <span className="text-xs text-muted-foreground">
                                    {command.hint}
                                </span>
                            </li>
                        ))
                    )}
                </ul>
            </DialogContent>
        </Dialog>
    );
}
