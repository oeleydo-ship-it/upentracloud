import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    AppWindow,
    Globe,
    Plus,
    Server as ServerIcon,
    Settings2,
} from 'lucide-react';
import { type FormEvent, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { EmptyState } from '@/components/upentra/empty-state';
import { type Status, StatusDot } from '@/components/upentra/status-dot';

type TeamDomainRow = {
    ulid: string;
    hostname: string;
    kind: string;
    isPrimary?: boolean;
    verified: boolean;
    verifiedAt: string | null;
    certificateStatus: string;
    certificateExpiresAt: string | null;
    failureReason: string | null;
    canManage?: boolean;
    application: {
        ulid: string;
        name: string;
    };
    server: {
        ulid: string;
        name: string;
        ipv4: string | null;
    };
};

type AppOption = {
    ulid: string;
    name: string;
    serverName: string;
    serverIpv4: string | null;
};

function certDot(status: string): { status: Status; label: string } {
    switch (status) {
        case 'issued':
        case 'cloudflare':
            return { status: 'ready', label: 'Active' };
        case 'pending':
            return { status: 'running', label: 'Issuing' };
        case 'failed':
            return { status: 'failed', label: 'Failed' };
        default:
            return { status: 'offline', label: 'None' };
    }
}

export default function DomainsIndex({
    domains,
    applications = [],
}: {
    domains: TeamDomainRow[];
    applications?: AppOption[];
}) {
    const errors = usePage().props.errors as Record<string, string | undefined>;

    const [addOpen, setAddOpen] = useState(false);
    const [addAppUlid, setAddAppUlid] = useState(applications[0]?.ulid ?? '');
    const [addHostname, setAddHostname] = useState('');
    const [adding, setAdding] = useState(false);

    const handleAddDomain = (e: FormEvent) => {
        e.preventDefault();
        if (!addAppUlid || !addHostname.trim()) {
            return;
        }
        setAdding(true);
        router.post(
            `/apps/${addAppUlid}/domains`,
            { hostname: addHostname.trim() },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setAddHostname('');
                    setAddOpen(false);
                },
                onFinish: () => setAdding(false),
            },
        );
    };

    const activeSslCount = domains.filter((d) =>
        ['issued', 'cloudflare'].includes(d.certificateStatus),
    ).length;
    const failedSslCount = domains.filter(
        (d) => d.certificateStatus === 'failed',
    ).length;

    return (
        <>
            <Head title="Networking & Domains" />
            <div className="mx-auto flex w-full max-w-[1440px] flex-1 flex-col gap-6 p-6 lg:p-8">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <div className="flex flex-wrap items-center gap-3">
                            <h1 className="text-3xl font-bold tracking-tight">
                                Networking &amp; Domains
                            </h1>
                            {domains.length > 0 ? (
                                <div className="flex items-center gap-2 text-xs">
                                    <span className="rounded-full bg-muted px-2.5 py-0.5 font-medium text-muted-foreground">
                                        {domains.length} total
                                    </span>
                                    <span className="rounded-full bg-emerald-500/15 px-2.5 py-0.5 font-medium text-emerald-700 dark:text-emerald-400">
                                        {activeSslCount} SSL active
                                    </span>
                                    {failedSslCount > 0 ? (
                                        <span className="rounded-full bg-destructive/15 px-2.5 py-0.5 font-medium text-destructive">
                                            {failedSslCount} SSL needs attention
                                        </span>
                                    ) : null}
                                </div>
                            ) : null}
                        </div>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Select any domain to inspect live DNS records, test
                            port 80/443 connectivity, and configure Let&apos;s
                            Encrypt SSL certificates.
                        </p>
                    </div>

                    {applications.length > 0 ? (
                        <Button
                            type="button"
                            className="rounded-full px-5"
                            onClick={() => setAddOpen(true)}
                        >
                            <Plus className="mr-1.5 size-4" />
                            Add Custom Domain
                        </Button>
                    ) : null}
                </div>

                {domains.length === 0 ? (
                    <EmptyState
                        title="No domains yet"
                        description="Deploy an app to get an automatic domain, or add your own custom domain here."
                        action={
                            applications.length > 0 ? (
                                <Button onClick={() => setAddOpen(true)}>
                                    Add Custom Domain
                                </Button>
                            ) : undefined
                        }
                    />
                ) : (
                    <div className="overflow-x-auto rounded-xl border bg-card shadow-2xs">
                        <table className="w-full min-w-[780px] text-left text-sm">
                            <thead className="border-b bg-muted/30 text-xs text-muted-foreground">
                                <tr>
                                    <th className="px-4 py-3 font-medium">
                                        Hostname
                                    </th>
                                    <th className="px-4 py-3 font-medium">
                                        Application
                                    </th>
                                    <th className="px-4 py-3 font-medium">
                                        Server &amp; IP
                                    </th>
                                    <th className="px-4 py-3 font-medium">
                                        DNS
                                    </th>
                                    <th className="px-4 py-3 font-medium">
                                        SSL Certificate
                                    </th>
                                    <th className="px-4 py-3 text-right font-medium">
                                        Manage
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {domains.map((domain) => {
                                    const ssl = certDot(
                                        domain.certificateStatus,
                                    );
                                    const detailHref = `/domains/${domain.ulid}`;
                                    return (
                                        <tr
                                            key={domain.ulid}
                                            onClick={() =>
                                                router.visit(detailHref)
                                            }
                                            className="cursor-pointer transition-colors hover:bg-muted/25"
                                        >
                                            <td className="px-4 py-3.5">
                                                <div className="flex items-center gap-2.5">
                                                    <div className="rounded-md bg-primary/10 p-1.5 text-primary">
                                                        <Globe className="size-4" />
                                                    </div>
                                                    <div>
                                                        <div className="flex flex-wrap items-center gap-2">
                                                            <Link
                                                                href={detailHref}
                                                                onClick={(e) =>
                                                                    e.stopPropagation()
                                                                }
                                                                className="font-mono font-semibold text-primary hover:underline"
                                                            >
                                                                {
                                                                    domain.hostname
                                                                }
                                                            </Link>
                                                            {domain.kind ===
                                                            'platform' ? (
                                                                <span className="rounded bg-muted px-1.5 py-0.5 text-[11px] font-medium text-muted-foreground">
                                                                    Platform
                                                                </span>
                                                            ) : (
                                                                <span className="rounded bg-primary/10 px-1.5 py-0.5 text-[11px] font-medium text-primary">
                                                                    Custom
                                                                </span>
                                                            )}
                                                            {domain.isPrimary ? (
                                                                <span className="rounded bg-emerald-500/15 px-1.5 py-0.5 text-[11px] font-medium text-emerald-700 dark:text-emerald-400">
                                                                    Primary
                                                                </span>
                                                            ) : null}
                                                        </div>
                                                        {domain.failureReason ? (
                                                            <div className="mt-0.5 max-w-md truncate text-xs text-destructive">
                                                                {
                                                                    domain.failureReason
                                                                }
                                                            </div>
                                                        ) : null}
                                                    </div>
                                                </div>
                                            </td>
                                            <td
                                                className="px-4 py-3.5"
                                                onClick={(e) =>
                                                    e.stopPropagation()
                                                }
                                            >
                                                <Link
                                                    href={`/apps/${domain.application.ulid}?tab=domains`}
                                                    className="inline-flex items-center gap-1.5 font-medium text-foreground hover:text-primary hover:underline"
                                                >
                                                    <AppWindow className="size-3.5 text-muted-foreground" />
                                                    {domain.application.name}
                                                </Link>
                                            </td>
                                            <td
                                                className="px-4 py-3.5"
                                                onClick={(e) =>
                                                    e.stopPropagation()
                                                }
                                            >
                                                <Link
                                                    href={`/servers/${domain.server.ulid}`}
                                                    className="inline-flex items-center gap-1.5 font-medium text-foreground hover:text-primary hover:underline"
                                                >
                                                    <ServerIcon className="size-3.5 text-muted-foreground" />
                                                    {domain.server.name}
                                                </Link>
                                                {domain.server.ipv4 ? (
                                                    <div className="font-mono text-xs text-muted-foreground">
                                                        {domain.server.ipv4}
                                                    </div>
                                                ) : null}
                                            </td>
                                            <td className="px-4 py-3.5">
                                                <StatusDot
                                                    status={
                                                        domain.verified
                                                            ? 'ready'
                                                            : 'pending'
                                                    }
                                                    label={
                                                        domain.verified
                                                            ? 'Verified'
                                                            : 'Pending'
                                                    }
                                                />
                                            </td>
                                            <td className="px-4 py-3.5">
                                                <StatusDot
                                                    status={ssl.status}
                                                    label={ssl.label}
                                                />
                                                {domain.certificateExpiresAt ? (
                                                    <div className="text-[11px] text-muted-foreground">
                                                        Exp{' '}
                                                        {new Date(
                                                            domain.certificateExpiresAt,
                                                        ).toLocaleDateString()}
                                                    </div>
                                                ) : null}
                                            </td>
                                            <td
                                                className="px-4 py-3.5 text-right"
                                                onClick={(e) =>
                                                    e.stopPropagation()
                                                }
                                            >
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="outline"
                                                    asChild
                                                >
                                                    <Link href={detailHref}>
                                                        <Settings2 className="mr-1.5 size-3.5" />
                                                        Configure &amp; SSL
                                                    </Link>
                                                </Button>
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>

            {/* ADD CUSTOM DOMAIN MODAL */}
            <Dialog open={addOpen} onOpenChange={setAddOpen}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Add Custom Domain</DialogTitle>
                        <DialogDescription>
                            Attach a custom domain or subdomain to any deployed
                            application.
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        onSubmit={handleAddDomain}
                        className="flex flex-col gap-4"
                    >
                        <div className="space-y-1.5">
                            <Label htmlFor="domain-app">Application</Label>
                            <select
                                id="domain-app"
                                value={addAppUlid}
                                onChange={(e) => setAddAppUlid(e.target.value)}
                                className="flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                            >
                                {applications.map((a) => (
                                    <option key={a.ulid} value={a.ulid}>
                                        {a.name} ({a.serverName})
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="domain-hostname">Hostname</Label>
                            <Input
                                id="domain-hostname"
                                value={addHostname}
                                onChange={(e) => setAddHostname(e.target.value)}
                                placeholder="app.yourdomain.com"
                                className="font-mono text-sm"
                                required
                            />
                            <InputError message={errors.hostname} />
                        </div>
                        <div className="flex justify-end gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setAddOpen(false)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                disabled={
                                    adding ||
                                    !addAppUlid ||
                                    addHostname.trim() === ''
                                }
                            >
                                {adding ? 'Adding…' : 'Add Domain'}
                            </Button>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}
