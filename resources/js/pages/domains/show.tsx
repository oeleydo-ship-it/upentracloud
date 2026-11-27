import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    Activity,
    AppWindow,
    ArrowLeft,
    Check,
    CheckCircle2,
    Copy,
    ExternalLink,
    Globe,
    Lock,
    Network,
    RefreshCw,
    Server as ServerIcon,
    ShieldAlert,
    ShieldCheck,
    Star,
    Trash2,
    XCircle,
} from 'lucide-react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { type Status, StatusDot } from '@/components/upentra/status-dot';
import { useClipboard } from '@/hooks/use-clipboard';

type DnsRecordsMap = {
    A: string[];
    AAAA: string[];
    CNAME: string[];
    TXT: string[];
    NS: string[];
};

type DomainDetail = {
    ulid: string;
    hostname: string;
    kind: string;
    isPrimary: boolean;
    verified: boolean;
    verifiedAt: string | null;
    certificateStatus: string;
    certificateExpiresAt: string | null;
    failureReason: string | null;
    canManage: boolean;
    createdAt: string | null;
};

type DomainApplication = {
    ulid: string;
    name: string;
    slug: string;
    forceHttps: boolean;
    canUpdate: boolean;
};

type DomainServer = {
    ulid: string;
    name: string;
    ipv4: string | null;
};

type DomainCheckResult = {
    dnsResolvedIp: string | null;
    serverIp: string | null;
    matchesServer: boolean;
    records: DnsRecordsMap;
    httpStatus: number | null;
    httpLatencyMs: number | null;
    httpsStatus: number | null;
    httpsLatencyMs: number | null;
    port80Open: boolean;
    port443Open: boolean;
    checkedAt: string;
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

function formatDaysUntil(isoDate: string): string {
    const diffMs = new Date(isoDate).getTime() - Date.now();
    const days = Math.ceil(diffMs / (1000 * 60 * 60 * 24));
    if (days < 0) {
        return `Expired ${Math.abs(days)}d ago`;
    }
    if (days === 0) {
        return 'Expires today';
    }
    return `${days}d remaining`;
}

function CopyButton({
    value,
    copied,
    onCopy,
}: {
    value: string;
    copied: string | null;
    onCopy: (text: string) => void;
}) {
    return (
        <button
            type="button"
            onClick={() => onCopy(value)}
            title={`Copy ${value}`}
            className="inline-flex items-center rounded p-1 text-primary hover:bg-primary/10"
        >
            {copied === value ? (
                <Check className="size-3.5 text-emerald-600" />
            ) : (
                <Copy className="size-3.5" />
            )}
        </button>
    );
}

export default function DomainShow({
    domain,
    application,
    server,
    dnsRecords,
}: {
    domain: DomainDetail;
    application: DomainApplication;
    server: DomainServer;
    dnsRecords: DnsRecordsMap;
}) {
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const [copied, copy] = useClipboard();

    const [liveRecords, setLiveRecords] = useState<DnsRecordsMap>(dnsRecords);
    const [checkResult, setCheckResult] = useState<DomainCheckResult | null>(
        null,
    );
    const [checking, setChecking] = useState(false);
    const [verifyLoading, setVerifyLoading] = useState(false);
    const [sslLoading, setSslLoading] = useState(false);
    const [forceHttpsLoading, setForceHttpsLoading] = useState(false);
    const [primaryLoading, setPrimaryLoading] = useState(false);

    const ssl = certDot(domain.certificateStatus);
    const isSslActive = ['issued', 'cloudflare'].includes(
        domain.certificateStatus,
    );
    const apexHost = domain.hostname.startsWith('www.')
        ? domain.hostname.slice(4)
        : domain.hostname;
    const isSubdomain =
        apexHost.split('.').length > 2 && !domain.hostname.startsWith('www.');

    const runConnectionTest = async () => {
        setChecking(true);
        try {
            const xsrf = document.cookie
                .split('; ')
                .find((row) => row.startsWith('XSRF-TOKEN='))
                ?.split('=')[1];
            const res = await fetch(
                `/apps/${application.ulid}/domains/${domain.ulid}/test`,
                {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        ...(xsrf
                            ? { 'X-XSRF-TOKEN': decodeURIComponent(xsrf) }
                            : {}),
                    },
                    body: JSON.stringify({}),
                },
            );
            if (res.ok) {
                const json = (await res.json()) as DomainCheckResult;
                setCheckResult(json);
                if (json.records) {
                    setLiveRecords(json.records);
                }
            }
        } finally {
            setChecking(false);
        }
    };

    const handleVerifyDns = () => {
        setVerifyLoading(true);
        router.post(
            `/apps/${application.ulid}/domains/${domain.ulid}/verify`,
            {},
            {
                preserveScroll: true,
                onFinish: () => setVerifyLoading(false),
            },
        );
    };

    const handleIssueSsl = () => {
        setSslLoading(true);
        router.post(
            `/apps/${application.ulid}/domains/${domain.ulid}/ssl`,
            {},
            {
                preserveScroll: true,
                onFinish: () => setSslLoading(false),
            },
        );
    };

    const handleToggleForceHttps = () => {
        setForceHttpsLoading(true);
        router.post(
            `/apps/${application.ulid}/domains/${domain.ulid}/force-https`,
            { force_https: !application.forceHttps },
            {
                preserveScroll: true,
                onFinish: () => setForceHttpsLoading(false),
            },
        );
    };

    const handleSetPrimary = () => {
        setPrimaryLoading(true);
        router.post(
            `/apps/${application.ulid}/domains/${domain.ulid}/primary`,
            {},
            {
                preserveScroll: true,
                onFinish: () => setPrimaryLoading(false),
            },
        );
    };

    const handleRemoveDomain = () => {
        if (confirm(`Remove ${domain.hostname} from ${application.name}?`)) {
            router.delete(`/apps/${application.ulid}/domains/${domain.ulid}`, {
                data: { redirect_to_index: true },
            });
        }
    };

    const recordRows: Array<{
        type: keyof DnsRecordsMap;
        label: string;
        values: string[];
    }> = [
        { type: 'A', label: 'IPv4 Address', values: liveRecords.A },
        { type: 'AAAA', label: 'IPv6 Address', values: liveRecords.AAAA },
        { type: 'CNAME', label: 'Canonical Name', values: liveRecords.CNAME },
        { type: 'TXT', label: 'Text Records', values: liveRecords.TXT },
        { type: 'NS', label: 'Nameservers', values: liveRecords.NS },
    ];

    const aRecordMatches =
        server.ipv4 !== null && liveRecords.A.includes(server.ipv4);

    return (
        <>
            <Head title={`${domain.hostname} — Networking & Domains`} />
            <div className="mx-auto flex w-full max-w-[1280px] flex-1 flex-col gap-6 p-6 lg:p-8">
                {/* BACK LINK & HEADER */}
                <div className="flex flex-col gap-4">
                    <Link
                        href="/domains"
                        className="inline-flex w-fit items-center gap-1.5 text-sm font-medium text-muted-foreground transition-colors hover:text-foreground"
                    >
                        <ArrowLeft className="size-4" />
                        Back to Networking &amp; Domains
                    </Link>

                    <div className="flex flex-wrap items-start justify-between gap-4">
                        <div className="flex items-start gap-3">
                            <div className="rounded-xl bg-primary/10 p-2.5 text-primary">
                                <Globe className="size-6" />
                            </div>
                            <div>
                                <div className="flex flex-wrap items-center gap-2.5">
                                    <h1 className="font-mono text-2xl font-bold tracking-tight sm:text-3xl">
                                        {domain.hostname}
                                    </h1>
                                    <Badge
                                        variant={
                                            domain.kind === 'platform'
                                                ? 'secondary'
                                                : 'outline'
                                        }
                                    >
                                        {domain.kind === 'platform'
                                            ? 'Platform'
                                            : 'Custom'}
                                    </Badge>
                                    {domain.isPrimary ? (
                                        <Badge className="bg-emerald-500/15 text-emerald-700 hover:bg-emerald-500/20 dark:text-emerald-400">
                                            <Star className="mr-1 size-3 fill-current" />
                                            Primary
                                        </Badge>
                                    ) : null}
                                    <a
                                        href={`${isSslActive ? 'https' : 'http'}://${domain.hostname}`}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="inline-flex items-center gap-1 rounded-md border px-2.5 py-1 text-xs font-medium text-primary hover:bg-primary/5"
                                    >
                                        Open <ExternalLink className="size-3" />
                                    </a>
                                </div>
                                <div className="mt-1.5 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-muted-foreground">
                                    <Link
                                        href={`/apps/${application.ulid}?tab=domains`}
                                        className="inline-flex items-center gap-1.5 hover:text-foreground hover:underline"
                                    >
                                        <AppWindow className="size-3.5" />
                                        {application.name}
                                    </Link>
                                    <Link
                                        href={`/servers/${server.ulid}`}
                                        className="inline-flex items-center gap-1.5 hover:text-foreground hover:underline"
                                    >
                                        <ServerIcon className="size-3.5" />
                                        {server.name}
                                        {server.ipv4 ? (
                                            <span className="font-mono text-xs">
                                                ({server.ipv4})
                                            </span>
                                        ) : null}
                                    </Link>
                                </div>
                            </div>
                        </div>

                        <div className="flex flex-wrap items-center gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                disabled={checking}
                                onClick={() => void runConnectionTest()}
                            >
                                <RefreshCw
                                    className={`mr-1.5 size-4 ${checking ? 'animate-spin' : ''}`}
                                />
                                {checking
                                    ? 'Testing DNS & Ports…'
                                    : 'Run Live Diagnostics'}
                            </Button>
                            {domain.canManage && !domain.verified ? (
                                <Button
                                    type="button"
                                    disabled={verifyLoading}
                                    onClick={handleVerifyDns}
                                >
                                    {verifyLoading
                                        ? 'Verifying…'
                                        : 'Verify DNS Now'}
                                </Button>
                            ) : null}
                        </div>
                    </div>
                </div>

                <InputError message={errors.hostname} />

                {/* 1. REQUIRED DNS RECORDS & LIVE DNS LOOKUP */}
                <section className="rounded-xl border bg-card p-5 shadow-2xs">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h2 className="flex items-center gap-2 text-base font-semibold">
                                <Activity className="size-4 text-primary" />
                                1. DNS Configuration &amp; Live Record Lookup
                            </h2>
                            <p className="mt-0.5 text-xs text-muted-foreground">
                                Configure these records at your DNS provider,
                                then verify to route traffic through Nginx.
                            </p>
                        </div>
                        <StatusDot
                            status={domain.verified ? 'ready' : 'pending'}
                            label={
                                domain.verified
                                    ? 'DNS Verified'
                                    : 'Verification Pending'
                            }
                        />
                    </div>

                    {/* Copyable Required DNS Records Table (Apex @ and www) */}
                    {server.ipv4 ? (
                        <div className="mt-4">
                            <div className="mb-2 text-xs font-medium tracking-wide text-muted-foreground uppercase">
                                Required DNS Records
                            </div>
                            <div className="overflow-x-auto rounded-lg border bg-muted/20">
                                <table className="w-full min-w-[540px] text-left text-xs">
                                    <thead className="border-b bg-muted/40 text-muted-foreground">
                                        <tr>
                                            <th className="px-3.5 py-2.5 font-medium">
                                                Type
                                            </th>
                                            <th className="px-3.5 py-2.5 font-medium">
                                                Host / Name
                                            </th>
                                            <th className="px-3.5 py-2.5 font-medium">
                                                Value / Target
                                            </th>
                                            <th className="px-3.5 py-2.5 font-medium">
                                                TTL
                                            </th>
                                            <th className="px-3.5 py-2.5 font-medium">
                                                Status
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y">
                                        <tr>
                                            <td className="px-3.5 py-2.5 font-mono font-semibold">
                                                A
                                            </td>
                                            <td className="px-3.5 py-2.5 font-mono">
                                                <div className="inline-flex items-center gap-1.5">
                                                    <span>
                                                        {isSubdomain
                                                            ? domain.hostname
                                                            : `@ (${apexHost})`}
                                                    </span>
                                                    <CopyButton
                                                        value={
                                                            isSubdomain
                                                                ? domain.hostname
                                                                : '@'
                                                        }
                                                        copied={copied}
                                                        onCopy={copy}
                                                    />
                                                </div>
                                            </td>
                                            <td className="px-3.5 py-2.5 font-mono font-medium">
                                                <div className="inline-flex items-center gap-1.5">
                                                    <span>{server.ipv4}</span>
                                                    <CopyButton
                                                        value={server.ipv4}
                                                        copied={copied}
                                                        onCopy={copy}
                                                    />
                                                </div>
                                            </td>
                                            <td className="px-3.5 py-2.5 text-muted-foreground">
                                                300 / Auto
                                            </td>
                                            <td className="px-3.5 py-2.5">
                                                {aRecordMatches ? (
                                                    <span className="inline-flex items-center gap-1 font-medium text-emerald-600 dark:text-emerald-400">
                                                        <CheckCircle2 className="size-3.5" />
                                                        Matched
                                                    </span>
                                                ) : (
                                                    <span className="inline-flex items-center gap-1 text-muted-foreground">
                                                        <XCircle className="size-3.5" />
                                                        Not matched
                                                    </span>
                                                )}
                                            </td>
                                        </tr>
                                        {!isSubdomain ? (
                                            <tr>
                                                <td className="px-3.5 py-2.5 font-mono font-semibold">
                                                    CNAME
                                                </td>
                                                <td className="px-3.5 py-2.5 font-mono">
                                                    <div className="inline-flex items-center gap-1.5">
                                                        <span>www</span>
                                                        <CopyButton
                                                            value="www"
                                                            copied={copied}
                                                            onCopy={copy}
                                                        />
                                                    </div>
                                                </td>
                                                <td className="px-3.5 py-2.5 font-mono font-medium">
                                                    <div className="inline-flex items-center gap-1.5">
                                                        <span>{apexHost}</span>
                                                        <CopyButton
                                                            value={apexHost}
                                                            copied={copied}
                                                            onCopy={copy}
                                                        />
                                                    </div>
                                                </td>
                                                <td className="px-3.5 py-2.5 text-muted-foreground">
                                                    300 / Auto
                                                </td>
                                                <td className="px-3.5 py-2.5 text-muted-foreground">
                                                    Optional (www)
                                                </td>
                                            </tr>
                                        ) : null}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    ) : null}

                    {/* Live DNS Lookup Table (A, AAAA, CNAME, TXT, NS) */}
                    <div className="mt-5">
                        <div className="mb-2 flex items-center justify-between">
                            <span className="text-xs font-medium tracking-wide text-muted-foreground uppercase">
                                Live DNS Records ({domain.hostname})
                            </span>
                            {checkResult ? (
                                <span className="text-[11px] text-muted-foreground">
                                    Checked{' '}
                                    {new Date(
                                        checkResult.checkedAt,
                                    ).toLocaleTimeString()}
                                </span>
                            ) : null}
                        </div>
                        <div className="overflow-x-auto rounded-lg border">
                            <table className="w-full min-w-[540px] text-left text-xs">
                                <thead className="border-b bg-muted/30 text-muted-foreground">
                                    <tr>
                                        <th className="w-24 px-3.5 py-2 font-medium">
                                            Record
                                        </th>
                                        <th className="w-40 px-3.5 py-2 font-medium">
                                            Description
                                        </th>
                                        <th className="px-3.5 py-2 font-medium">
                                            Resolved Values
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {recordRows.map((row) => (
                                        <tr key={row.type}>
                                            <td className="px-3.5 py-2.5 font-mono font-semibold">
                                                {row.type}
                                            </td>
                                            <td className="px-3.5 py-2.5 text-muted-foreground">
                                                {row.label}
                                            </td>
                                            <td className="px-3.5 py-2.5 font-mono">
                                                {row.values.length > 0 ? (
                                                    <div className="flex flex-wrap gap-1.5">
                                                        {row.values.map(
                                                            (val, idx) => (
                                                                <span
                                                                    key={`${row.type}-${idx}`}
                                                                    className="inline-flex items-center gap-1 rounded bg-muted px-2 py-0.5 text-[11px]"
                                                                >
                                                                    {val}
                                                                    <CopyButton
                                                                        value={
                                                                            val
                                                                        }
                                                                        copied={
                                                                            copied
                                                                        }
                                                                        onCopy={
                                                                            copy
                                                                        }
                                                                    />
                                                                </span>
                                                            ),
                                                        )}
                                                    </div>
                                                ) : (
                                                    <span className="text-muted-foreground italic">
                                                        None found
                                                    </span>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>

                {/* 2. SSL / TLS CERTIFICATE & FORCE HTTPS */}
                <div className="grid gap-6 lg:grid-cols-2">
                    <section className="rounded-xl border bg-card p-5 shadow-2xs">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h2 className="flex items-center gap-2 text-base font-semibold">
                                <Lock className="size-4 text-primary" />
                                2. SSL / TLS Certificate (Let&apos;s Encrypt)
                            </h2>
                            <StatusDot status={ssl.status} label={ssl.label} />
                        </div>

                        {domain.failureReason ? (
                            <div className="mt-4 flex items-start gap-2 rounded-lg border border-destructive/30 bg-destructive/5 p-3 text-xs text-destructive">
                                <ShieldAlert className="mt-0.5 size-4 shrink-0" />
                                <div>
                                    <div className="font-semibold">
                                        Certificate issuance failed
                                    </div>
                                    <div className="mt-0.5">
                                        {domain.failureReason}
                                    </div>
                                </div>
                            </div>
                        ) : (
                            <p className="mt-3 text-xs text-muted-foreground">
                                {isSslActive
                                    ? 'HTTPS is active and auto-renewed by Certbot.'
                                    : 'Ensure port 80 is open and DNS points to your server, then issue a free Let’s Encrypt SSL certificate.'}
                            </p>
                        )}

                        {domain.certificateExpiresAt ? (
                            <div className="mt-4 grid grid-cols-2 gap-3 rounded-lg border bg-muted/20 p-3 text-xs">
                                <div>
                                    <div className="text-muted-foreground">
                                        Expires On
                                    </div>
                                    <div className="mt-0.5 font-medium">
                                        {new Date(
                                            domain.certificateExpiresAt,
                                        ).toLocaleDateString()}
                                    </div>
                                </div>
                                <div>
                                    <div className="text-muted-foreground">
                                        Validity
                                    </div>
                                    <div className="mt-0.5 font-medium">
                                        {formatDaysUntil(
                                            domain.certificateExpiresAt,
                                        )}
                                    </div>
                                </div>
                            </div>
                        ) : null}

                        <div className="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-lg border bg-muted/20 px-3.5 py-3">
                            <div>
                                <div className="text-xs font-semibold">
                                    Force HTTPS Redirect
                                </div>
                                <div className="text-[11px] text-muted-foreground">
                                    Redirect all HTTP (port 80) traffic to HTTPS
                                    (port 443) for {application.name}.
                                </div>
                            </div>
                            {domain.canManage ? (
                                <Button
                                    type="button"
                                    size="sm"
                                    variant={
                                        application.forceHttps
                                            ? 'default'
                                            : 'outline'
                                    }
                                    disabled={forceHttpsLoading}
                                    onClick={handleToggleForceHttps}
                                >
                                    {forceHttpsLoading
                                        ? 'Updating…'
                                        : application.forceHttps
                                          ? 'Enabled'
                                          : 'Disabled'}
                                </Button>
                            ) : (
                                <Badge variant="secondary">
                                    {application.forceHttps
                                        ? 'Enabled'
                                        : 'Disabled'}
                                </Badge>
                            )}
                        </div>

                        <div className="mt-4 flex flex-wrap items-center gap-2">
                            {domain.canManage ? (
                                <Button
                                    type="button"
                                    size="sm"
                                    disabled={sslLoading}
                                    onClick={handleIssueSsl}
                                >
                                    <ShieldCheck className="mr-1.5 size-4" />
                                    {sslLoading
                                        ? 'Queueing SSL…'
                                        : domain.certificateStatus === 'failed'
                                          ? 'Retry SSL Certificate'
                                          : isSslActive
                                            ? 'Renew / Reissue SSL'
                                            : 'Issue SSL Certificate'}
                                </Button>
                            ) : null}
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                asChild
                            >
                                <Link
                                    href={`/apps/${application.ulid}?tab=settings`}
                                >
                                    App Nginx Settings →
                                </Link>
                            </Button>
                        </div>
                    </section>

                    {/* 3. LIVE HTTP/HTTPS & PORT 80/443 CONNECTIVITY */}
                    <section className="rounded-xl border bg-card p-5 shadow-2xs">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h2 className="flex items-center gap-2 text-base font-semibold">
                                <Network className="size-4 text-primary" />
                                3. Live HTTP/HTTPS &amp; Port Connectivity
                            </h2>
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                disabled={checking}
                                onClick={() => void runConnectionTest()}
                            >
                                <RefreshCw
                                    className={`mr-1.5 size-3.5 ${checking ? 'animate-spin' : ''}`}
                                />
                                {checking ? 'Testing…' : 'Test Connectivity'}
                            </Button>
                        </div>

                        <p className="mt-1 text-xs text-muted-foreground">
                            Tests live TCP reachability on ports 80 and 443 plus
                            HTTP/HTTPS response codes.
                        </p>

                        {checkResult ? (
                            <div className="mt-4 grid grid-cols-2 gap-3 text-xs">
                                <div className="rounded-lg border bg-muted/20 p-3">
                                    <div className="text-muted-foreground">
                                        Port 80 (TCP)
                                    </div>
                                    <div className="mt-1 flex items-center gap-1.5 font-semibold">
                                        {checkResult.port80Open ? (
                                            <>
                                                <CheckCircle2 className="size-4 text-emerald-600" />
                                                <span>Open</span>
                                            </>
                                        ) : (
                                            <>
                                                <XCircle className="size-4 text-destructive" />
                                                <span>Closed / Unreachable</span>
                                            </>
                                        )}
                                    </div>
                                </div>
                                <div className="rounded-lg border bg-muted/20 p-3">
                                    <div className="text-muted-foreground">
                                        Port 443 (TCP)
                                    </div>
                                    <div className="mt-1 flex items-center gap-1.5 font-semibold">
                                        {checkResult.port443Open ? (
                                            <>
                                                <CheckCircle2 className="size-4 text-emerald-600" />
                                                <span>Open</span>
                                            </>
                                        ) : (
                                            <>
                                                <XCircle className="size-4 text-destructive" />
                                                <span>Closed / Unreachable</span>
                                            </>
                                        )}
                                    </div>
                                </div>
                                <div className="rounded-lg border bg-muted/20 p-3">
                                    <div className="text-muted-foreground">
                                        HTTP Response
                                    </div>
                                    <div className="mt-1 font-mono font-semibold">
                                        {checkResult.httpStatus !== null
                                            ? `HTTP ${checkResult.httpStatus}${checkResult.httpLatencyMs !== null ? ` (${checkResult.httpLatencyMs}ms)` : ''}`
                                            : 'Unreachable'}
                                    </div>
                                </div>
                                <div className="rounded-lg border bg-muted/20 p-3">
                                    <div className="text-muted-foreground">
                                        HTTPS Response
                                    </div>
                                    <div className="mt-1 font-mono font-semibold">
                                        {checkResult.httpsStatus !== null
                                            ? `HTTP ${checkResult.httpsStatus}${checkResult.httpsLatencyMs !== null ? ` (${checkResult.httpsLatencyMs}ms)` : ''}`
                                            : 'No TLS / Unreachable'}
                                    </div>
                                </div>
                            </div>
                        ) : (
                            <div className="mt-4 rounded-lg border border-dashed p-6 text-center text-xs text-muted-foreground">
                                Click <strong>Test Connectivity</strong> to
                                probe ports 80/443 and HTTP/HTTPS status in real
                                time.
                            </div>
                        )}
                    </section>
                </div>

                {/* 4. PRIMARY DOMAIN & REMOVE DOMAIN CONTROLS */}
                <section className="rounded-xl border bg-card p-5 shadow-2xs">
                    <h2 className="text-base font-semibold">
                        4. Domain Controls
                    </h2>
                    <div className="mt-4 grid gap-4 md:grid-cols-2">
                        <div className="flex items-center justify-between gap-4 rounded-lg border p-4">
                            <div>
                                <div className="flex items-center gap-1.5 text-sm font-semibold">
                                    <Star className="size-4 text-amber-500" />
                                    Primary Domain
                                </div>
                                <div className="mt-0.5 text-xs text-muted-foreground">
                                    {domain.isPrimary
                                        ? `${domain.hostname} is currently the primary domain for ${application.name}.`
                                        : domain.verified
                                          ? `Use ${domain.hostname} as the main address for ${application.name}.`
                                          : 'Verify DNS before setting this domain as primary.'}
                                </div>
                            </div>
                            {domain.canManage && !domain.isPrimary ? (
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    disabled={
                                        primaryLoading || !domain.verified
                                    }
                                    onClick={handleSetPrimary}
                                >
                                    {primaryLoading
                                        ? 'Saving…'
                                        : 'Set as Primary'}
                                </Button>
                            ) : domain.isPrimary ? (
                                <Badge className="bg-emerald-500/15 text-emerald-700 dark:text-emerald-400">
                                    Primary
                                </Badge>
                            ) : null}
                        </div>

                        {domain.kind !== 'platform' ? (
                            <div className="flex items-center justify-between gap-4 rounded-lg border border-destructive/30 bg-destructive/5 p-4">
                                <div>
                                    <div className="text-sm font-semibold text-destructive">
                                        Remove Custom Domain
                                    </div>
                                    <div className="mt-0.5 text-xs text-muted-foreground">
                                        Detaches {domain.hostname} from{' '}
                                        {application.name} and reloads Nginx.
                                    </div>
                                </div>
                                {domain.canManage ? (
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="destructive"
                                        onClick={handleRemoveDomain}
                                    >
                                        <Trash2 className="mr-1.5 size-3.5" />
                                        Remove
                                    </Button>
                                ) : null}
                            </div>
                        ) : (
                            <div className="flex items-center justify-between gap-4 rounded-lg border bg-muted/20 p-4">
                                <div>
                                    <div className="text-sm font-semibold">
                                        Platform Domain
                                    </div>
                                    <div className="mt-0.5 text-xs text-muted-foreground">
                                        This free platform address is managed
                                        automatically and cannot be removed.
                                    </div>
                                </div>
                            </div>
                        )}
                    </div>
                </section>
            </div>
        </>
    );
}
