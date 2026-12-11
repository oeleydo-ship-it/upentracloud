import { router } from '@inertiajs/react';
import { AppWindow, Lock, Search, ShieldCheck } from 'lucide-react';
import type { FormEvent } from 'react';
import { useEffect, useMemo, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { TeamRole } from '@/types';

export type PermissionOption = {
    value: string;
    label: string;
    description: string;
};

export type TeamAppOption = {
    ulid: string;
    name: string;
    slug: string;
    serverName: string;
    typeLabel: string;
};

export type MemberAccessTarget = {
    ulid: string;
    name: string;
    email: string;
    role: TeamRole;
    customPermissions: string[] | null;
    effectivePermissions: string[];
    restrictToAssignedSites: boolean;
    assignedAppUlids: string[];
};

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    teamBaseUrl: string;
    member: MemberAccessTarget | null;
    roles: TeamRole[];
    availablePermissions: PermissionOption[];
    rolePermissions: Record<string, string[]>;
    teamApps: TeamAppOption[];
};

export function MemberAccessDialog({
    open,
    onOpenChange,
    teamBaseUrl,
    member,
    roles,
    availablePermissions,
    rolePermissions,
    teamApps,
}: Props) {
    const [role, setRole] = useState<TeamRole>('developer');
    const [useCustomPermissions, setUseCustomPermissions] = useState(false);
    const [selectedPermissions, setSelectedPermissions] = useState<string[]>(
        [],
    );
    const [restrictSites, setRestrictSites] = useState(false);
    const [assignedAppUlids, setAssignedAppUlids] = useState<string[]>([]);
    const [siteQuery, setSiteQuery] = useState('');
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        if (!member || !open) {
            return;
        }
        setRole(member.role);
        setUseCustomPermissions(member.customPermissions !== null);
        setSelectedPermissions(
            member.customPermissions ??
                rolePermissions[member.role] ??
                member.effectivePermissions,
        );
        setRestrictSites(member.restrictToAssignedSites);
        setAssignedAppUlids(member.assignedAppUlids);
        setSiteQuery('');
    }, [member, open, rolePermissions]);

    const handleRoleChange = (nextRole: TeamRole) => {
        setRole(nextRole);
        if (!useCustomPermissions) {
            setSelectedPermissions(rolePermissions[nextRole] ?? []);
        }
    };

    const toggleCustomPermissions = (checked: boolean) => {
        setUseCustomPermissions(checked);
        if (!checked) {
            setSelectedPermissions(rolePermissions[role] ?? []);
        }
    };

    const togglePermission = (value: string) => {
        setSelectedPermissions((prev) =>
            prev.includes(value)
                ? prev.filter((p) => p !== value)
                : [...prev, value],
        );
    };

    const toggleSite = (ulid: string) => {
        setAssignedAppUlids((prev) =>
            prev.includes(ulid)
                ? prev.filter((id) => id !== ulid)
                : [...prev, ulid],
        );
    };

    const filteredApps = useMemo(() => {
        const q = siteQuery.trim().toLowerCase();
        if (!q) {
            return teamApps;
        }
        return teamApps.filter(
            (a) =>
                a.name.toLowerCase().includes(q) ||
                a.slug.toLowerCase().includes(q) ||
                a.serverName.toLowerCase().includes(q),
        );
    }, [teamApps, siteQuery]);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (!member) {
            return;
        }

        setSaving(true);
        router.put(
            `${teamBaseUrl}/members/${member.ulid}/access`,
            {
                role,
                use_custom_permissions: useCustomPermissions,
                permissions: useCustomPermissions ? selectedPermissions : [],
                restrict_to_assigned_sites: restrictSites,
                assigned_app_ulids: restrictSites ? assignedAppUlids : [],
            },
            {
                preserveScroll: true,
                onSuccess: () => onOpenChange(false),
                onFinish: () => setSaving(false),
            },
        );
    };

    if (!member) {
        return null;
    }

    const activePermissions = useCustomPermissions
        ? selectedPermissions
        : (rolePermissions[role] ?? []);

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle className="flex items-center gap-2">
                        <ShieldCheck className="size-4 text-primary" />
                        Role Privileges &amp; Site Access — {member.name}
                    </DialogTitle>
                    <DialogDescription>
                        Customize granular permissions and restrict{' '}
                        <span className="font-medium text-foreground">
                            {member.email}
                        </span>{' '}
                        so they only have access to assigned sites.
                    </DialogDescription>
                </DialogHeader>

                <form onSubmit={submit} className="grid gap-6 py-2">
                    {/* ROLE & PRIVILEGES */}
                    <div className="grid gap-3 rounded-lg border bg-muted/20 p-4">
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <Label
                                    htmlFor="member-access-role"
                                    className="text-sm font-semibold"
                                >
                                    Base role &amp; privileges
                                </Label>
                                <p className="text-xs text-muted-foreground">
                                    Start from a role preset or toggle custom
                                    privileges below.
                                </p>
                            </div>
                            <select
                                id="member-access-role"
                                value={role}
                                onChange={(e) =>
                                    handleRoleChange(e.target.value as TeamRole)
                                }
                                className="h-9 rounded-md border border-input bg-background px-3 text-sm capitalize"
                            >
                                {roles.map((r) => (
                                    <option key={r} value={r}>
                                        {r.charAt(0).toUpperCase() + r.slice(1)}
                                    </option>
                                ))}
                            </select>
                        </div>

                        <label className="flex cursor-pointer items-center gap-2.5 rounded-md border bg-background px-3 py-2 text-xs font-medium">
                            <Checkbox
                                checked={useCustomPermissions}
                                onCheckedChange={(checked) =>
                                    toggleCustomPermissions(Boolean(checked))
                                }
                            />
                            <span>
                                Customize privileges for this member (override
                                role defaults)
                            </span>
                        </label>

                        <div className="grid gap-2 sm:grid-cols-2">
                            {availablePermissions.map((perm) => {
                                const checked = activePermissions.includes(
                                    perm.value,
                                );
                                return (
                                    <label
                                        key={perm.value}
                                        className={`flex items-start gap-2.5 rounded-md border px-3 py-2 text-xs transition-colors ${
                                            useCustomPermissions
                                                ? 'cursor-pointer bg-background hover:border-primary/40'
                                                : 'cursor-default bg-muted/40 opacity-80'
                                        }`}
                                    >
                                        <Checkbox
                                            checked={checked}
                                            disabled={!useCustomPermissions}
                                            onCheckedChange={() =>
                                                togglePermission(perm.value)
                                            }
                                            className="mt-0.5"
                                        />
                                        <div className="min-w-0">
                                            <p className="font-medium text-foreground">
                                                {perm.label}
                                            </p>
                                            <p className="mt-0.5 text-[11px] leading-snug text-muted-foreground">
                                                {perm.description}
                                            </p>
                                        </div>
                                    </label>
                                );
                            })}
                        </div>
                    </div>

                    {/* SITE ACCESS SCOPING */}
                    <div className="grid gap-3 rounded-lg border bg-muted/20 p-4">
                        <div className="flex items-start justify-between gap-3">
                            <div>
                                <p className="flex items-center gap-1.5 text-sm font-semibold">
                                    <Lock className="size-3.5 text-primary" />
                                    Assigned sites scope
                                </p>
                                <p className="text-xs text-muted-foreground">
                                    When restricted, this user can only view,
                                    deploy, or manage the specific sites checked
                                    below.
                                </p>
                            </div>
                        </div>

                        <div className="grid gap-2 sm:grid-cols-2">
                            <button
                                type="button"
                                onClick={() => setRestrictSites(false)}
                                className={`rounded-lg border px-3 py-2.5 text-left text-xs transition-colors ${
                                    !restrictSites
                                        ? 'border-primary bg-primary/10 text-foreground'
                                        : 'border-border bg-background text-muted-foreground hover:border-primary/40'
                                }`}
                            >
                                <p className="font-semibold">All team sites</p>
                                <p className="mt-0.5 text-[11px] opacity-80">
                                    Access every current and future site in this
                                    team.
                                </p>
                            </button>
                            <button
                                type="button"
                                onClick={() => setRestrictSites(true)}
                                className={`rounded-lg border px-3 py-2.5 text-left text-xs transition-colors ${
                                    restrictSites
                                        ? 'border-primary bg-primary/10 text-foreground'
                                        : 'border-border bg-background text-muted-foreground hover:border-primary/40'
                                }`}
                            >
                                <p className="font-semibold">
                                    Only assigned sites ({assignedAppUlids.length})
                                </p>
                                <p className="mt-0.5 text-[11px] opacity-80">
                                    Strictly limited to the sites selected
                                    below.
                                </p>
                            </button>
                        </div>

                        {restrictSites ? (
                            <div className="grid gap-2.5">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <div className="relative flex-1">
                                        <Search className="pointer-events-none absolute top-2.5 left-2.5 size-3.5 text-muted-foreground" />
                                        <Input
                                            value={siteQuery}
                                            onChange={(e) =>
                                                setSiteQuery(e.target.value)
                                            }
                                            placeholder="Filter sites by name or server…"
                                            className="h-8 pl-8 text-xs"
                                        />
                                    </div>
                                    <div className="flex items-center gap-1.5">
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            className="h-8 px-2.5 text-xs"
                                            onClick={() =>
                                                setAssignedAppUlids(
                                                    teamApps.map((a) => a.ulid),
                                                )
                                            }
                                        >
                                            Select all
                                        </Button>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="ghost"
                                            className="h-8 px-2.5 text-xs"
                                            onClick={() =>
                                                setAssignedAppUlids([])
                                            }
                                        >
                                            Clear
                                        </Button>
                                    </div>
                                </div>

                                {teamApps.length === 0 ? (
                                    <p className="rounded-md border border-dashed bg-background p-4 text-center text-xs text-muted-foreground">
                                        No sites exist in this team yet.
                                    </p>
                                ) : (
                                    <div className="max-h-52 divide-y overflow-y-auto rounded-md border bg-background">
                                        {filteredApps.map((app) => {
                                            const checked =
                                                assignedAppUlids.includes(
                                                    app.ulid,
                                                );
                                            return (
                                                <label
                                                    key={app.ulid}
                                                    className="flex cursor-pointer items-center gap-3 px-3 py-2.5 text-xs hover:bg-muted/40"
                                                >
                                                    <Checkbox
                                                        checked={checked}
                                                        onCheckedChange={() =>
                                                            toggleSite(app.ulid)
                                                        }
                                                    />
                                                    <AppWindow className="size-3.5 shrink-0 text-muted-foreground" />
                                                    <div className="min-w-0 flex-1">
                                                        <p className="truncate font-medium text-foreground">
                                                            {app.name}
                                                        </p>
                                                        <p className="truncate text-[11px] text-muted-foreground">
                                                            {app.serverName} ·{' '}
                                                            {app.typeLabel}
                                                        </p>
                                                    </div>
                                                </label>
                                            );
                                        })}
                                    </div>
                                )}
                            </div>
                        ) : null}
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => onOpenChange(false)}
                            disabled={saving}
                        >
                            Cancel
                        </Button>
                        <Button type="submit" disabled={saving}>
                            {saving ? 'Saving…' : 'Save privileges & sites'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
