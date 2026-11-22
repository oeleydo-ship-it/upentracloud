import { Link, router, usePage } from '@inertiajs/react';
import { Check, ChevronsUpDown, Plus } from 'lucide-react';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';

export function TeamSwitcher() {
    const { currentTeam, teams } = usePage().props;

    if (!currentTeam) {
        return null;
    }

    const switchTo = (ulid: string) => {
        if (ulid !== currentTeam.ulid) {
            router.put('/current-team', { team: ulid });
        }
    };

    return (
        <SidebarMenu>
            <SidebarMenuItem>
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <SidebarMenuButton
                            size="lg"
                            className="data-[state=open]:bg-sidebar-accent"
                            aria-label={`Current team: ${currentTeam.name}. Switch team`}
                        >
                            <span className="flex size-8 shrink-0 items-center justify-center rounded-md border border-sidebar-border text-[13px] font-semibold">
                                {currentTeam.name.charAt(0).toUpperCase()}
                            </span>
                            <span className="grid flex-1 text-left leading-tight">
                                <span className="truncate font-medium">
                                    {currentTeam.name}
                                </span>
                                {currentTeam.role ? (
                                    <span className="truncate text-xs text-sidebar-foreground/70 capitalize">
                                        {currentTeam.role}
                                    </span>
                                ) : null}
                            </span>
                            <ChevronsUpDown className="ml-auto size-4 opacity-70" />
                        </SidebarMenuButton>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent
                        align="start"
                        className="w-(--radix-dropdown-menu-trigger-width) min-w-60"
                    >
                        <DropdownMenuLabel className="text-xs text-muted-foreground">
                            Teams
                        </DropdownMenuLabel>
                        {teams.map((team) => (
                            <DropdownMenuItem
                                key={team.ulid}
                                onSelect={() => switchTo(team.ulid)}
                            >
                                <span className="flex-1 truncate">
                                    {team.name}
                                </span>
                                {team.ulid === currentTeam.ulid ? (
                                    <Check
                                        className="size-4"
                                        aria-label="Current team"
                                    />
                                ) : null}
                            </DropdownMenuItem>
                        ))}
                        <DropdownMenuSeparator />
                        <DropdownMenuItem asChild>
                            <Link href="/teams/create">
                                <Plus className="size-4" />
                                Create team
                            </Link>
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
            </SidebarMenuItem>
        </SidebarMenu>
    );
}
