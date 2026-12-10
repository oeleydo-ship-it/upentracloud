import {
    Bug,
    Clock,
    Flame,
    Lock,
    Puzzle,
    ShieldAlert,
    ShieldCheck,
    Wrench,
} from 'lucide-react';
import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';
import type { Overview, SeverityLevel } from './types';
import { SEVERITY_LABELS, formatDate } from './types';

const RATING_CLASS: Record<string, string> = {
    Excellent: 'text-live',
    Good: 'text-live',
    'Needs Attention': 'text-caution',
    'High Risk': 'text-halt',
    Critical: 'text-halt',
};

/** The score and the summary cards. Shows "Not Scanned" until a scan has completed. */
export function SecurityOverview({ overview }: { overview: Overview }) {
    const { score, cards } = overview;
    const severities = (
        ['critical', 'high', 'medium', 'low'] as SeverityLevel[]
    ).filter((s) => (cards.vulnerabilities.bySeverity[s] ?? 0) > 0);

    return (
        <div className="flex flex-col gap-6">
            <section
                aria-label="Security score"
                className="flex flex-col gap-4 rounded-lg border p-5 sm:flex-row sm:items-center"
            >
                <div className="flex min-w-40 flex-col">
                    <span className="text-xs font-medium tracking-wide text-muted-foreground uppercase">
                        Security score
                    </span>
                    {score.value === null ? (
                        <>
                            <span className="text-3xl font-semibold">
                                Not Scanned
                            </span>
                            <span className="text-sm text-muted-foreground">
                                Run a scan to get a score.
                            </span>
                        </>
                    ) : (
                        <>
                            <span className="text-4xl font-semibold tabular-nums">
                                {score.value}
                                <span className="text-lg text-muted-foreground">
                                    /100
                                </span>
                            </span>
                            <span
                                className={cn(
                                    'text-sm font-medium',
                                    RATING_CLASS[score.rating ?? ''],
                                )}
                            >
                                {score.rating}
                            </span>
                        </>
                    )}
                </div>
                {score.checks.length > 0 ? (
                    <div className="flex-1">
                        <p className="mb-2 text-xs text-muted-foreground">
                            Based on {score.basedOn} of {score.of} checks
                            {score.scannedAt
                                ? ` · scanned ${formatDate(score.scannedAt)}`
                                : ''}
                        </p>
                        <ul className="grid gap-1 text-sm sm:grid-cols-2">
                            {score.checks.map((c) => (
                                <li
                                    key={c.key}
                                    className="flex items-baseline justify-between gap-2"
                                >
                                    <span
                                        className={cn(
                                            !c.ran && 'text-muted-foreground',
                                        )}
                                        title={c.detail}
                                    >
                                        {c.label}
                                    </span>
                                    <span className="text-xs text-muted-foreground tabular-nums">
                                        {!c.ran
                                            ? 'Not checked'
                                            : c.deduction > 0
                                              ? `−${c.deduction}`
                                              : 'OK'}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </div>
                ) : null}
            </section>

            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <Card
                    icon={<Flame className="size-4" />}
                    label="Active threats"
                    value={
                        score.value === null
                            ? 'Not Scanned'
                            : String(cards.activeThreats)
                    }
                    note="Open Critical or High vulnerabilities"
                    tone={cards.activeThreats > 0 ? 'halt' : undefined}
                />
                <Card
                    icon={<ShieldAlert className="size-4" />}
                    label="Malware"
                    value="Not Scanned"
                    note="Malware scanning arrives in a later release."
                />
                <Card
                    icon={<Bug className="size-4" />}
                    label="Vulnerabilities"
                    value={
                        score.value === null
                            ? 'Not Scanned'
                            : String(cards.vulnerabilities.open)
                    }
                    note={
                        severities.length > 0
                            ? severities
                                  .map(
                                      (s) =>
                                          `${cards.vulnerabilities.bySeverity[s]} ${SEVERITY_LABELS[s]}`,
                                  )
                                  .join(' · ')
                            : 'Open findings'
                    }
                    tone={
                        cards.vulnerabilities.open > 0 ? 'caution' : undefined
                    }
                />
                <Card
                    icon={<Puzzle className="size-4" />}
                    label="Security plugins"
                    value={`${cards.plugins.installed} of ${cards.plugins.of}`}
                    note={`${cards.plugins.active} active`}
                />
                <Card
                    icon={<Clock className="size-4" />}
                    label="Last scan"
                    value={
                        cards.lastScan
                            ? cards.lastScan.status === 'completed'
                                ? 'Completed'
                                : 'Failed'
                            : 'Never'
                    }
                    note={
                        cards.lastScan
                            ? formatDate(cards.lastScan.finishedAt)
                            : 'No scan has run yet.'
                    }
                    tone={
                        cards.lastScan?.status === 'failed' ? 'halt' : undefined
                    }
                />
                <Card
                    icon={<ShieldCheck className="size-4" />}
                    label="Firewall"
                    value={cards.firewall.active ? 'Active' : 'Not active'}
                    note={
                        cards.firewall.plugin ??
                        'Install Wordfence or Solid Security.'
                    }
                    tone={cards.firewall.active ? 'live' : undefined}
                />
                <Card
                    icon={<Lock className="size-4" />}
                    label="SSL"
                    value={
                        cards.ssl.status === 'valid'
                            ? 'Valid'
                            : cards.ssl.status === 'expiring'
                              ? 'Expiring soon'
                              : 'Missing'
                    }
                    note={
                        cards.ssl.expiresAt
                            ? `Expires ${formatDate(cards.ssl.expiresAt)}`
                            : 'No verified domain with a certificate.'
                    }
                    tone={
                        cards.ssl.status === 'valid'
                            ? 'live'
                            : cards.ssl.status === 'expiring'
                              ? 'caution'
                              : 'halt'
                    }
                />
                <Card
                    icon={<Wrench className="size-4" />}
                    label="WordPress core"
                    value={cards.core.version ?? 'Unknown'}
                    note={
                        cards.core.version === null
                            ? 'Run a scan to read the version.'
                            : !cards.core.checked
                              ? "Couldn't check for updates."
                              : cards.core.update
                                ? `${cards.core.update} available: update from Overview & Updates.`
                                : 'Up to date'
                    }
                    tone={cards.core.update ? 'caution' : undefined}
                />
            </div>
        </div>
    );
}

function Card({
    icon,
    label,
    value,
    note,
    tone,
}: {
    icon: ReactNode;
    label: string;
    value: string;
    note: string;
    tone?: 'live' | 'caution' | 'halt';
}) {
    return (
        <div className="flex flex-col gap-1 rounded-lg border p-4">
            <span className="flex items-center gap-1.5 text-xs font-medium text-muted-foreground">
                {icon}
                {label}
            </span>
            <span
                className={cn(
                    'text-lg font-semibold',
                    tone === 'live' && 'text-live',
                    tone === 'caution' && 'text-caution',
                    tone === 'halt' && 'text-halt',
                )}
            >
                {value}
            </span>
            <span className="text-xs text-muted-foreground">{note}</span>
        </div>
    );
}
