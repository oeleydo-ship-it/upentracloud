import { Monitor, Moon, Search, Sun } from 'lucide-react';
import { useState } from 'react';
import { Breadcrumbs } from '@/components/breadcrumbs';
import { Button } from '@/components/ui/button';
import { SidebarTrigger } from '@/components/ui/sidebar';
import { CommandPalette } from '@/components/upentra/command-palette';
import { type Appearance, useAppearance } from '@/hooks/use-appearance';
import type { BreadcrumbItem as BreadcrumbItemType } from '@/types';

const nextAppearance: Record<Appearance, Appearance> = {
    light: 'dark',
    dark: 'system',
    system: 'light',
};

const appearanceLabel: Record<Appearance, string> = {
    light: 'Light theme',
    dark: 'Dark theme',
    system: 'System theme',
};

function ThemeToggle() {
    const { appearance, updateAppearance } = useAppearance();
    const Icon =
        appearance === 'light' ? Sun : appearance === 'dark' ? Moon : Monitor;

    return (
        <Button
            variant="ghost"
            size="icon"
            onClick={() => updateAppearance(nextAppearance[appearance])}
            aria-label={`${appearanceLabel[appearance]}. Switch to ${appearanceLabel[nextAppearance[appearance]].toLowerCase()}`}
            title={appearanceLabel[appearance]}
        >
            <Icon className="size-4" />
        </Button>
    );
}

export function AppSidebarHeader({
    breadcrumbs = [],
}: {
    breadcrumbs?: BreadcrumbItemType[];
}) {
    const [paletteOpen, setPaletteOpen] = useState(false);
    const isMac =
        typeof navigator !== 'undefined' && /Mac/i.test(navigator.platform);

    return (
        <header className="flex h-14 shrink-0 items-center gap-2 border-b border-border bg-card px-4">
            <div className="flex min-w-0 flex-1 items-center gap-2">
                <SidebarTrigger className="-ml-1" />
                <Breadcrumbs breadcrumbs={breadcrumbs} />
            </div>
            <Button
                variant="outline"
                size="sm"
                onClick={() => setPaletteOpen(true)}
                className="hidden gap-2 text-muted-foreground sm:inline-flex"
            >
                <Search className="size-4" aria-hidden="true" />
                Jump to
                <kbd className="rounded-sm border px-1.5 text-[11px]">
                    {isMac ? '⌘K' : 'Ctrl K'}
                </kbd>
            </Button>
            <Button
                variant="ghost"
                size="icon"
                onClick={() => setPaletteOpen(true)}
                className="sm:hidden"
                aria-label="Jump to"
            >
                <Search className="size-4" />
            </Button>
            <ThemeToggle />
            <CommandPalette open={paletteOpen} onOpenChange={setPaletteOpen} />
        </header>
    );
}
