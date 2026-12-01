import { Head, Link, router } from '@inertiajs/react';
import {
    CheckCircle2,
    CircleHelp,
    KeyRound,
    ScanLine,
    ShieldAlert,
    ShieldCheck,
    TriangleAlert,
    XCircle,
} from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { timeAgo } from '@/components/upentra/alert-badges';
import { cn } from '@/lib/utils';

type Check = {
    key: string;
    label: string;
    status: 'pass' | 'warn' | 'fail' | 'unknown';
    severity: 'high' | 'medium' | 'low';
    detail: string;
};

type Scan = {
    status: 'completed' | 'failed';
    score: number | null;
    checks: Check[];
    details: {
        firewallRules?: string[];
        jails?: Array<{ name: string; banned: number | null }>;
        publicPorts?: number[];
    };
    error: string | null;
    at: string;
    by: string | null;
};

type ServerRow = {
    ulid: string;
    name: string;
    ready: boolean;
    canScan: boolean;
    scan: Scan | null;
};

type TeamSecurity = {
    membersTotal: number;
    membersWithout2fa: number;
    without2fa: Array<{ name: string; email: string }> | null;
    youHave2fa: boolean;
    tokens: {
        total: number;
        neverUsed: number;
        noExpiry: number;
        unusedFor90Days: number;
    };
    ipRules: number;
    teamUlid: string;
};

const STATUS_ICON = {
    pass: <CheckCircle2 className="size-4 text-emerald-600" />,
    warn: <TriangleAlert className="size-4 text-amber-500" />,
    fail: <XCircle className="size-4 text-red-600" />,
    unknown: <CircleHelp className="size-4 text-muted-foreground" />,
};

function scoreTone(score: number | null): string {
    if (score === null) {
        return 'text-muted-foreground';
    }
    return score >= 85
        ? 'text-emerald-600 dark:text-emerald-400'
        : score >= 60
          ? 'text-amber-600 dark:text-amber-400'
          : 'text-red-600 dark:text-red-400';
}

function TeamCard({
    title,
    good,
    children,
    action,
}: {
    title: string;
    good: boolean;
    children: React.ReactNode;
    action?: React.ReactNode;
}) {
    return (
        <div className="flex flex-col rounded-xl border bg-card p-4 shadow-2xs">
            <div className="flex items-center gap-2">
                {good ? (
                    <ShieldCheck className="size-4 text-emerald-600" />
                ) : (
                    <ShieldAlert className="size-4 text-amber-500" />
                )}
                <h3 className="text-sm font-semibold">{title}</h3>
            </div>
            <div className="mt-2 flex-1 text-sm text-muted-foreground">
                {children}
            </div>
            {action ? <div className="mt-3">{action}</div> : null}
        </div>
    );
}

function ServerCard({ server }: { server: ServerRow }) {
    const [scanning, setScanning] = useState(false);
    const scan = server.scan;

    const run = () => {
        setScanning(true);
        router.post(
            `/servers/${server.ulid}/security-scan`,
            {},
            { preserveScroll: true, onFinish: () => setScanning(false) },
        );
    };

    return (
        <section
            aria-labelledby={`sec-${server.ulid}`}
            className="rounded-xl border bg-card shadow-2xs"
        >
            <div className="flex flex-wrap items-center justify-between gap-3 border-b px-4 py-3">
                <div className="flex items-center gap-3">
                    <div
                        className={cn(
                            'text-2xl font-bold tabular-nums',
                            scoreTone(scan?.score ?? null),
                        )}
                        aria-label={
                            scan?.score != null
                                ? `Score ${scan.score} out of 100`
                                : 'Not scored'
                        }
                    >
                        {scan?.score ?? '—'}
                    </div>
                    <div>
                        <h2 id={`sec-${server.ulid}`} className="font-semibold">
                            <Link
                                href={`/servers/${server.ulid}`}
                                className="text-primary hover:underline"
                            >
                                {server.name}
                            </Link>
                        </h2>
                        <p className="text-xs text-muted-foreground">
                            {scan
                                ? `Scanned ${timeAgo(scan.at)}${scan.by ? ` by ${scan.by}` : ''}`
                                : 'Never scanned'}
                        </p>
                    </div>
                </div>
                {server.canScan ? (
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={run}
                        disabled={!server.ready || scanning}
                        title={server.ready ? undefined : 'Server is not ready'}
                    >
                        <ScanLine className="mr-1.5 size-3.5" />
                        {scanning ? 'Scanning…' : 'Scan now'}
                    </Button>
                ) : null}
            </div>

            {scan?.status === 'failed' ? (
                <p className="px-4 py-3 text-sm text-destructive">
                    The last scan failed: {scan.error}
                </p>
            ) : null}

            {scan && scan.checks.length > 0 ? (
                <ul className="divide-y">
                    {scan.checks.map((c) => (
                        <li
                            key={c.key}
                            className="flex items-start gap-3 px-4 py-2.5 text-sm"
                        >
                            <span className="mt-0.5" aria-label={c.status}>
                                {STATUS_ICON[c.status]}
                            </span>
                            <div className="min-w-0 flex-1">
                                <div className="font-medium">{c.label}</div>
                                <div className="text-xs text-muted-foreground">
                                    {c.detail}
                                </div>
                            </div>
                            <span className="text-[11px] text-muted-foreground uppercase">
                                {c.severity}
                            </span>
                        </li>
                    ))}
                </ul>
            ) : !scan ? (
                <p className="px-4 py-3 text-sm text-muted-foreground">
                    Run a scan to check the firewall, SSH settings, brute-force
                    protection, pending updates and open ports. It only reads;
                    nothing on the server changes.
                </p>
            ) : null}

            {scan?.details.firewallRules &&
            scan.details.firewallRules.length > 0 ? (
                <details className="border-t px-4 py-2.5 text-xs">
                    <summary className="cursor-pointer font-medium">
                        Firewall rules ({scan.details.firewallRules.length})
                    </summary>
                    <pre className="mt-2 overflow-x-auto font-mono whitespace-pre text-muted-foreground">
                        {scan.details.firewallRules.join('\n')}
                    </pre>
                </details>
            ) : null}
        </section>
    );
}

export default function SecurityIndex({
    team,
    servers,
}: {
    team: TeamSecurity;
    servers: ServerRow[];
}) {
    return (
        <>
            <Head title="Security" />
            <div className="mx-auto flex w-full max-w-[1200px] flex-1 flex-col gap-6 p-6 lg:p-10">
                <header>
                    <h1 className="text-2xl font-bold tracking-tight">
                        Security center
                    </h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        Account protection for this project and a read-only
                        security scan of each server.
                    </p>
                </header>

                <div className="grid gap-4 md:grid-cols-3">
                    <TeamCard
                        title="Two-factor authentication"
                        good={team.membersWithout2fa === 0}
                        action={
                            !team.youHave2fa ? (
                                <Button size="sm" asChild>
                                    <Link href="/settings/security">
                                        <KeyRound className="mr-1.5 size-3.5" />
                                        Turn on 2FA for you
                                    </Link>
                                </Button>
                            ) : null
                        }
                    >
                        {team.membersWithout2fa === 0
                            ? `All ${team.membersTotal} member(s) use 2FA.`
                            : `${team.membersWithout2fa} of ${team.membersTotal} member(s) don't use 2FA.`}
                        {team.without2fa && team.without2fa.length > 0 ? (
                            <ul className="mt-2 space-y-0.5 text-xs">
                                {team.without2fa.map((m) => (
                                    <li key={m.email}>
                                        {m.name}{' '}
                                        <span className="text-muted-foreground">
                                            ({m.email})
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        ) : null}
                    </TeamCard>
                    <TeamCard
                        title="API tokens"
                        good={
                            team.tokens.noExpiry === 0 &&
                            team.tokens.unusedFor90Days === 0
                        }
                        action={
                            <Button size="sm" variant="outline" asChild>
                                <Link href="/settings/api-tokens">
                                    Manage tokens
                                </Link>
                            </Button>
                        }
                    >
                        {team.tokens.total === 0 ? (
                            'No API tokens for this project.'
                        ) : (
                            <ul className="space-y-0.5">
                                <li>{team.tokens.total} token(s)</li>
                                <li>
                                    {team.tokens.noExpiry} without an expiry
                                    date
                                </li>
                                <li>{team.tokens.neverUsed} never used</li>
                                <li>
                                    {team.tokens.unusedFor90Days} unused for 90+
                                    days
                                </li>
                            </ul>
                        )}
                    </TeamCard>
                    <TeamCard
                        title="IP allowlist"
                        good={team.ipRules > 0}
                        action={
                            <Button size="sm" variant="outline" asChild>
                                <Link
                                    href={`/teams/${team.teamUlid}/ip-restrictions`}
                                >
                                    Configure
                                </Link>
                            </Button>
                        }
                    >
                        {team.ipRules > 0
                            ? `${team.ipRules} rule(s) limit where the dashboard and API can be used from.`
                            : 'Off: the dashboard and API can be used from any address.'}
                    </TeamCard>
                </div>

                <h2 className="text-lg font-semibold">Servers</h2>
                {servers.length === 0 ? (
                    <div className="rounded-xl border border-dashed p-10 text-center text-sm text-muted-foreground">
                        No servers yet.
                    </div>
                ) : (
                    <div className="grid gap-4 lg:grid-cols-2">
                        {servers.map((s) => (
                            <ServerCard key={s.ulid} server={s} />
                        ))}
                    </div>
                )}
            </div>
        </>
    );
}

SecurityIndex.layout = {
    breadcrumbs: [{ title: 'Security', href: '/security' }],
};
