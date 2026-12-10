import { ExternalLink } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';
import { toast } from 'sonner';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { jsonRequest } from '@/lib/json-request';
import { cn } from '@/lib/utils';
import type { Finding, SeverityLevel } from './types';
import {
    SEVERITY_CLASSES,
    SEVERITY_LABELS,
    formatDate,
    securityUrl,
} from './types';

type Filter = 'open' | 'ignored' | 'resolved' | 'all';

/** Every finding with its advisory, and what can be done about it. */
export function VulnerabilitiesPanel({
    appUlid,
    canManage,
    refreshKey,
    onStarted,
}: {
    appUlid: string;
    canManage: boolean;
    refreshKey: number;
    onStarted: () => void;
}) {
    const [findings, setFindings] = useState<Finding[] | null>(null);
    const [attribution, setAttribution] = useState<{
        text: string;
        url: string;
    } | null>(null);
    const [filter, setFilter] = useState<Filter>('open');
    const [severity, setSeverity] = useState<SeverityLevel | ''>('');
    const [ignoring, setIgnoring] = useState<Finding | null>(null);
    const [busy, setBusy] = useState<string | null>(null);

    const load = useCallback(() => {
        const params = new URLSearchParams();
        if (filter !== 'all') {
            params.set('status', filter);
        }
        if (severity !== '') {
            params.set('severity', severity);
        }
        jsonRequest<{
            data: Finding[];
            attribution: { text: string; url: string };
        }>('GET', `${securityUrl(appUlid, '/findings')}?${params}`)
            .then((r) => {
                setFindings(r.data);
                setAttribution(r.attribution);
            })
            .catch((e: Error) => toast.error(e.message));
    }, [appUlid, filter, severity]);

    useEffect(load, [load, refreshKey]);

    const act = async (finding: Finding, path: string, done: string) => {
        setBusy(finding.id);
        try {
            await jsonRequest(
                'POST',
                securityUrl(appUlid, `/findings/${finding.id}/${path}`),
            );
            toast.success(done);
            onStarted();
            load();
        } catch (e) {
            toast.error((e as Error).message);
        } finally {
            setBusy(null);
        }
    };

    return (
        <div className="flex flex-col gap-4">
            <div className="flex flex-wrap items-center gap-2">
                {(['open', 'ignored', 'resolved', 'all'] as Filter[]).map(
                    (f) => (
                        <Button
                            key={f}
                            size="sm"
                            variant={filter === f ? 'default' : 'outline'}
                            onClick={() => setFilter(f)}
                        >
                            {f[0].toUpperCase() + f.slice(1)}
                        </Button>
                    ),
                )}
                <select
                    aria-label="Severity"
                    className="h-8 rounded-md border bg-background px-2 text-sm"
                    value={severity}
                    onChange={(e) =>
                        setSeverity(e.target.value as SeverityLevel | '')
                    }
                >
                    <option value="">All severities</option>
                    {(Object.keys(SEVERITY_LABELS) as SeverityLevel[]).map(
                        (s) => (
                            <option key={s} value={s}>
                                {SEVERITY_LABELS[s]}
                            </option>
                        ),
                    )}
                </select>
            </div>

            {findings === null ? (
                <p className="text-sm text-muted-foreground">Loading…</p>
            ) : findings.length === 0 ? (
                <p className="rounded-lg border p-6 text-center text-sm text-muted-foreground">
                    {filter === 'open'
                        ? 'No open vulnerabilities. Run a scan to check again.'
                        : 'Nothing here.'}
                </p>
            ) : (
                <ul className="flex flex-col gap-3">
                    {findings.map((f) => (
                        <li key={f.id} className="rounded-lg border p-4">
                            <details>
                                <summary className="flex cursor-pointer list-none flex-wrap items-center gap-2">
                                    <Badge
                                        className={SEVERITY_CLASSES[f.severity]}
                                    >
                                        {SEVERITY_LABELS[f.severity]}
                                    </Badge>
                                    <span className="font-medium">
                                        {f.title}
                                    </span>
                                    <span className="text-sm text-muted-foreground">
                                        {f.component} {f.installedVersion}
                                    </span>
                                    {f.status !== 'open' ? (
                                        <Badge variant="outline">
                                            {f.status === 'ignored'
                                                ? 'Ignored'
                                                : 'Resolved'}
                                        </Badge>
                                    ) : null}
                                </summary>
                                <FindingDetail finding={f} />
                            </details>
                            {canManage && f.status !== 'resolved' ? (
                                <div className="mt-3 flex flex-wrap gap-2">
                                    {f.status === 'open' &&
                                    f.fixedVersion !== null ? (
                                        f.componentType === 'core' ? (
                                            <span className="text-sm text-muted-foreground">
                                                Update WordPress core from
                                                Overview &amp; Updates.
                                            </span>
                                        ) : (
                                            <Button
                                                size="sm"
                                                disabled={busy === f.id}
                                                onClick={() =>
                                                    act(
                                                        f,
                                                        'update',
                                                        `Updating ${f.component}…`,
                                                    )
                                                }
                                            >
                                                Update to {f.fixedVersion}
                                            </Button>
                                        )
                                    ) : null}
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        disabled={busy === f.id}
                                        onClick={() =>
                                            act(
                                                f,
                                                'verify',
                                                'Scanning again to confirm the fix…',
                                            )
                                        }
                                    >
                                        Mark resolved
                                    </Button>
                                    {f.status === 'open' ? (
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            onClick={() => setIgnoring(f)}
                                        >
                                            Ignore
                                        </Button>
                                    ) : (
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            disabled={busy === f.id}
                                            onClick={() =>
                                                act(
                                                    f,
                                                    'unignore',
                                                    'Finding reopened.',
                                                )
                                            }
                                        >
                                            Stop ignoring
                                        </Button>
                                    )}
                                </div>
                            ) : null}
                        </li>
                    ))}
                </ul>
            )}

            {attribution ? (
                <p className="text-xs text-muted-foreground">
                    <a
                        href={attribution.url}
                        target="_blank"
                        rel="noreferrer"
                        className="underline"
                    >
                        {attribution.text}
                    </a>{' '}
                    CVE identifiers © The MITRE Corporation.
                </p>
            ) : null}

            <IgnoreDialog
                appUlid={appUlid}
                finding={ignoring}
                onClose={() => setIgnoring(null)}
                onDone={load}
            />
        </div>
    );
}

function FindingDetail({ finding: f }: { finding: Finding }) {
    return (
        <dl className="mt-3 grid gap-x-6 gap-y-2 text-sm sm:grid-cols-[10rem_1fr]">
            <dt className="text-muted-foreground">Component</dt>
            <dd>
                {f.component} ({f.componentType})
            </dd>
            <dt className="text-muted-foreground">Installed version</dt>
            <dd>{f.installedVersion}</dd>
            <dt className="text-muted-foreground">Affected versions</dt>
            <dd>{f.affected.join(', ') || '—'}</dd>
            <dt className="text-muted-foreground">Fixed in</dt>
            <dd>{f.fixedVersion ?? 'No fix released yet'}</dd>
            <dt className="text-muted-foreground">CVE</dt>
            <dd>
                {f.cve ? (
                    f.cveLink ? (
                        <a
                            href={f.cveLink}
                            target="_blank"
                            rel="noreferrer"
                            className="underline"
                        >
                            {f.cve}
                        </a>
                    ) : (
                        f.cve
                    )
                ) : (
                    '—'
                )}
                {f.cvssScore !== null ? ` · CVSS ${f.cvssScore}` : ''}
            </dd>
            <dt className="text-muted-foreground">Detected</dt>
            <dd>{formatDate(f.detectedAt)}</dd>
            {f.description ? (
                <>
                    <dt className="text-muted-foreground">Description</dt>
                    <dd className="whitespace-pre-line">{f.description}</dd>
                </>
            ) : null}
            {f.remediation ? (
                <>
                    <dt className="text-muted-foreground">
                        Recommended action
                    </dt>
                    <dd>{f.remediation}</dd>
                </>
            ) : null}
            {f.ignoreReason ? (
                <>
                    <dt className="text-muted-foreground">Ignored because</dt>
                    <dd>{f.ignoreReason}</dd>
                </>
            ) : null}
            <dt className="text-muted-foreground">References</dt>
            <dd className="flex flex-col gap-1">
                {f.advisoryUrl ? (
                    <a
                        href={f.advisoryUrl}
                        target="_blank"
                        rel="noreferrer"
                        className="inline-flex items-center gap-1 underline"
                    >
                        Wordfence advisory <ExternalLink className="size-3" />
                    </a>
                ) : null}
                {f.references.slice(0, 5).map((r) => (
                    <a
                        key={r}
                        href={r}
                        target="_blank"
                        rel="noreferrer"
                        className="truncate underline"
                    >
                        {r}
                    </a>
                ))}
            </dd>
        </dl>
    );
}

function IgnoreDialog({
    appUlid,
    finding,
    onClose,
    onDone,
}: {
    appUlid: string;
    finding: Finding | null;
    onClose: () => void;
    onDone: () => void;
}) {
    const [reason, setReason] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);

    const submit = async () => {
        if (finding === null) {
            return;
        }
        setSaving(true);
        setError(null);
        try {
            await jsonRequest(
                'POST',
                securityUrl(appUlid, `/findings/${finding.id}/ignore`),
                { reason },
            );
            toast.success('Finding ignored.');
            setReason('');
            onClose();
            onDone();
        } catch (e) {
            setError((e as Error).message);
        } finally {
            setSaving(false);
        }
    };

    return (
        <Dialog open={finding !== null} onOpenChange={(o) => !o && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Ignore this vulnerability?</DialogTitle>
                    <DialogDescription>
                        It stops counting toward the score and raising alerts.
                        Say why, for the activity log.
                    </DialogDescription>
                </DialogHeader>
                <div className="flex flex-col gap-2">
                    <Label htmlFor="ignore-reason">Reason</Label>
                    <textarea
                        id="ignore-reason"
                        className={cn(
                            'min-h-24 rounded-md border bg-background p-2 text-sm',
                        )}
                        maxLength={500}
                        value={reason}
                        onChange={(e) => setReason(e.target.value)}
                        placeholder="For example: the affected feature is turned off on this site."
                    />
                    {error ? (
                        <p className="text-sm text-destructive">{error}</p>
                    ) : null}
                </div>
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button
                        onClick={submit}
                        disabled={saving || reason.trim().length < 10}
                    >
                        Ignore
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
