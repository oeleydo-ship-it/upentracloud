import { RefreshCw, ShieldCheck } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { jsonRequest, pollJson } from '@/lib/json-request';
import { cn } from '@/lib/utils';
import { SecurityActivityPanel } from './security-activity-panel';
import { SecurityOverview } from './security-overview';
import { SecurityPluginsPanel } from './security-plugins-panel';
import type { Overview, Readiness, Scan, SecurityAction } from './types';
import { securityUrl } from './types';
import { VulnerabilitiesPanel } from './vulnerabilities-panel';

type SubTab = 'overview' | 'vulnerabilities' | 'plugins' | 'activity';

const SUB_TABS: { key: SubTab; label: string }[] = [
    { key: 'overview', label: 'Overview' },
    { key: 'vulnerabilities', label: 'Vulnerabilities' },
    { key: 'plugins', label: 'Security Plugins' },
    { key: 'activity', label: 'Activity & Alerts' },
];

const STAGE_LABELS: Record<string, string> = {
    queued: 'Waiting to start',
    readiness: 'Checking WordPress',
    inventory: 'Reading installed versions',
    matching: 'Matching against known vulnerabilities',
    findings: 'Recording findings',
};

/** The Security tab of a WordPress app. */
export function SecurityPanel({ appUlid }: { appUlid: string }) {
    const [overview, setOverview] = useState<Overview | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [sub, setSub] = useState<SubTab>('overview');
    const [refreshKey, setRefreshKey] = useState(0);
    const [checking, setChecking] = useState(false);
    const [starting, setStarting] = useState(false);
    const busyRef = useRef(false);

    const load = useCallback(
        (background = false) =>
            (background
                ? pollJson<Overview>
                : (u: string) => jsonRequest<Overview>('GET', u))(
                securityUrl(appUlid),
            )
                .then((o) => {
                    setOverview(o);
                    setError(null);
                    const busy =
                        o.runningScan !== null || o.runningAction !== null;
                    if (busyRef.current && !busy) {
                        setRefreshKey((k) => k + 1);
                    }
                    busyRef.current = busy;
                })
                .catch((e: Error) => setError(e.message)),
        [appUlid],
    );

    useEffect(() => {
        void load();
    }, [load]);

    // The overview answers from the last check; ask the server once when there isn't one.
    // Not while a scan or plugin change runs: it checks readiness itself and holds the server.
    const needsCheck =
        overview?.readiness.state === 'checking' &&
        overview.runningScan === null &&
        overview.runningAction === null;
    useEffect(() => {
        if (!needsCheck) {
            return;
        }
        setChecking(true);
        jsonRequest<{ readiness: Readiness }>(
            'POST',
            securityUrl(appUlid, '/readiness'),
        )
            .then(() => load(true))
            .catch((e: Error) => toast.error(e.message))
            .finally(() => setChecking(false));
    }, [needsCheck, appUlid, load]);

    // Poll while a scan or plugin change runs.
    const busy =
        overview?.runningScan != null || overview?.runningAction != null;
    useEffect(() => {
        if (!busy) {
            return;
        }
        const id = window.setInterval(() => void load(true), 3000);

        return () => window.clearInterval(id);
    }, [busy, load]);

    const recheck = async () => {
        setChecking(true);
        try {
            await jsonRequest<{ readiness: Readiness }>(
                'POST',
                securityUrl(appUlid, '/readiness'),
            );
            await load();
        } catch (e) {
            toast.error((e as Error).message);
        } finally {
            setChecking(false);
        }
    };

    const scan = async () => {
        setStarting(true);
        try {
            await jsonRequest<{ scan: Scan }>(
                'POST',
                securityUrl(appUlid, '/scans'),
            );
            await load();
        } catch (e) {
            toast.error((e as Error).message);
        } finally {
            setStarting(false);
        }
    };

    const cancel = async (running: Scan) => {
        try {
            await jsonRequest(
                'POST',
                securityUrl(appUlid, `/scans/${running.id}/cancel`),
            );
            await load();
        } catch (e) {
            toast.error((e as Error).message);
        }
    };

    if (overview === null) {
        return (
            <p className="text-sm text-muted-foreground">
                {error ?? 'Loading security…'}
            </p>
        );
    }

    const ready = overview.readiness.state === 'ready';
    const running = overview.runningScan;

    return (
        <div className="flex flex-col gap-6">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="flex items-center gap-2">
                    <ShieldCheck className="size-5 text-primary" />
                    <h2 className="text-lg font-semibold">
                        WordPress Security
                    </h2>
                </div>
                {overview.canManage ? (
                    <div className="flex gap-2">
                        {running ? (
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => cancel(running)}
                                disabled={
                                    running.status === 'running' &&
                                    running.stage === 'findings'
                                }
                            >
                                Cancel scan
                            </Button>
                        ) : null}
                        <Button
                            size="sm"
                            onClick={scan}
                            disabled={
                                !ready ||
                                starting ||
                                running !== null ||
                                overview.runningAction !== null
                            }
                        >
                            {running ? 'Scanning…' : 'Run vulnerability scan'}
                        </Button>
                    </div>
                ) : null}
            </div>

            {!ready && !running ? (
                <div
                    role="status"
                    className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-caution/40 bg-caution/10 p-4 text-sm"
                >
                    <span>{overview.readiness.message}</span>
                    {overview.readiness.state !== 'deploying' &&
                    overview.readiness.state !== 'checking' ? (
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={recheck}
                            disabled={checking}
                        >
                            <RefreshCw
                                className={cn(
                                    'size-3.5',
                                    checking && 'animate-spin',
                                )}
                            />
                            Check again
                        </Button>
                    ) : null}
                </div>
            ) : null}

            {running ? (
                <div
                    role="status"
                    className="flex flex-col gap-2 rounded-lg border p-4"
                >
                    <div className="flex justify-between text-sm">
                        <span>
                            {STAGE_LABELS[running.stage ?? 'queued'] ??
                                'Scanning'}
                            …
                        </span>
                        <span className="tabular-nums">
                            {running.progress}%
                        </span>
                    </div>
                    <div
                        className="h-2 overflow-hidden rounded-full bg-muted"
                        role="progressbar"
                        aria-label="Scan progress"
                        aria-valuemin={0}
                        aria-valuemax={100}
                        aria-valuenow={running.progress}
                    >
                        <div
                            className="h-full bg-primary transition-all"
                            style={{ width: `${running.progress}%` }}
                        />
                    </div>
                </div>
            ) : null}

            {overview.cards.lastScan?.status === 'failed' && !running ? (
                <p className="rounded-lg border border-halt/40 bg-halt/10 p-3 text-sm">
                    The last scan failed: {overview.cards.lastScan.error}
                </p>
            ) : null}

            <div
                role="tablist"
                aria-label="Security sections"
                className="flex gap-1 overflow-x-auto border-b"
            >
                {SUB_TABS.map((t) => (
                    <button
                        key={t.key}
                        type="button"
                        role="tab"
                        aria-selected={sub === t.key}
                        onClick={() => setSub(t.key)}
                        className={cn(
                            '-mb-px border-b-2 px-3 py-2 text-sm whitespace-nowrap',
                            sub === t.key
                                ? 'border-primary font-semibold text-primary'
                                : 'border-transparent text-muted-foreground hover:text-foreground',
                        )}
                    >
                        {t.label}
                    </button>
                ))}
            </div>

            {sub === 'overview' ? (
                <SecurityOverview overview={overview} />
            ) : null}
            {sub === 'vulnerabilities' ? (
                <VulnerabilitiesPanel
                    appUlid={appUlid}
                    canManage={overview.canManage && ready}
                    refreshKey={refreshKey}
                    onStarted={() => load()}
                />
            ) : null}
            {sub === 'plugins' ? (
                <SecurityPluginsPanel
                    appUlid={appUlid}
                    canManage={overview.canManage}
                    ready={ready}
                    runningAction={
                        overview.runningAction as SecurityAction | null
                    }
                    refreshKey={refreshKey}
                    onStarted={() => load()}
                />
            ) : null}
            {sub === 'activity' ? (
                <SecurityActivityPanel
                    appUlid={appUlid}
                    refreshKey={refreshKey}
                />
            ) : null}
        </div>
    );
}
