import { cn } from '@/lib/utils';

export type ServerTab =
    | 'overview'
    | 'insights'
    | 'networking'
    | 'databases'
    | 'backups'
    | 'cron'
    | 'workers'
    | 'logs'
    | 'activity'
    | 'settings';

const TABS: { value: ServerTab; label: string }[] = [
    { value: 'overview', label: 'Overview' },
    { value: 'insights', label: 'Insights' },
    { value: 'networking', label: 'Networking' },
    { value: 'databases', label: 'Databases' },
    { value: 'backups', label: 'Backups & Snapshots' },
    { value: 'cron', label: 'Cron' },
    { value: 'workers', label: 'Workers' },
    { value: 'logs', label: 'Logs' },
    { value: 'activity', label: 'Activity' },
    { value: 'settings', label: 'Settings' },
];

/** Tab bar for the server page; the panel below carries aria-labelledby the active tab. */
export function ServerTabs({
    value,
    onChange,
}: {
    value: ServerTab;
    onChange: (tab: ServerTab) => void;
}) {
    return (
        <div
            role="tablist"
            aria-label="Server sections"
            className="flex [scrollbar-width:none] gap-2 overflow-x-auto overflow-y-hidden border-b"
        >
            {TABS.map((tab) => (
                <button
                    key={tab.value}
                    id={`tab-${tab.value}`}
                    type="button"
                    role="tab"
                    aria-selected={value === tab.value}
                    aria-controls="server-panel"
                    onClick={() => onChange(tab.value)}
                    className={cn(
                        '-mb-px border-b-2 border-transparent px-3 py-2.5 text-sm whitespace-nowrap text-muted-foreground transition-colors hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                        value === tab.value &&
                            'border-primary font-medium text-primary',
                    )}
                >
                    {tab.label}
                </button>
            ))}
        </div>
    );
}

export function tabFromUrl(): ServerTab {
    const tab = new URLSearchParams(window.location.search).get('tab');

    return TABS.some((t) => t.value === tab) ? (tab as ServerTab) : 'overview';
}
