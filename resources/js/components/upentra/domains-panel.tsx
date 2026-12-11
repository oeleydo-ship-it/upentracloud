import { router, useForm, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    PlanLimitAlert,
    QuotaUsage,
} from '@/components/upentra/plan-limit-alert';
import type { QuotaStatus } from '@/components/upentra/plan-limit-alert';
import { StatusDot } from '@/components/upentra/status-dot';
import type { AppDomain } from '@/types/apps';

function certificate(domain: AppDomain): {
    label: string;
    tone: 'ready' | 'running' | 'failed' | 'offline';
} {
    if (!domain.verified) {
        return { label: 'Waiting for DNS', tone: 'offline' };
    }

    switch (domain.certificateStatus) {
        case 'cloudflare':
            return { label: 'HTTPS through Cloudflare', tone: 'ready' };
        case 'issued':
            return {
                label: domain.certificateExpiresAt
                    ? `HTTPS until ${new Date(domain.certificateExpiresAt).toLocaleDateString()}`
                    : 'HTTPS',
                tone: 'ready',
            };
        case 'pending':
            return { label: 'Getting a certificate', tone: 'running' };
        case 'failed':
            return { label: 'No certificate', tone: 'failed' };
        default:
            return { label: 'HTTP until the next deploy', tone: 'offline' };
    }
}

/**
 * Settings for a domain proxied through Cloudflare (orange cloud). Flexible makes
 * Cloudflare call the server over plain HTTP, which Force HTTPS redirects back to
 * HTTPS: a redirect loop.
 */
function CloudflareAdvice({ domain }: { domain: AppDomain }) {
    const issued = domain.certificateStatus === 'issued';

    return (
        <div className="mt-1 flex flex-col gap-1 text-sm text-muted-foreground">
            <p>
                This domain is proxied through Cloudflare. In Cloudflare, set
                SSL/TLS encryption to{' '}
                <strong className="font-medium text-foreground">
                    {issued ? 'Full (strict)' : 'Full'}
                </strong>
                {issued
                    ? ': your server has a trusted certificate.'
                    : ' until the certificate is issued, then Full (strict).'}{' '}
                Don&apos;t use Flexible: with Force HTTPS on, it causes a
                redirect loop.
            </p>
            {domain.txtRecord ? (
                <p>
                    To verify without reaching the server, add a TXT record{' '}
                    <span className="font-mono text-foreground">
                        {domain.txtRecord.name}
                    </span>{' '}
                    with the value{' '}
                    <span className="font-mono break-all text-foreground">
                        {domain.txtRecord.value}
                    </span>
                    .
                </p>
            ) : null}
        </div>
    );
}

export function DomainsPanel({
    appUlid,
    domains,
    serverIp,
    canManage,
    quota = null,
}: {
    appUlid: string;
    domains: AppDomain[];
    serverIp: string | null;
    canManage: boolean;
    /** Custom domains used and allowed on the team's plan. */
    quota?: QuotaStatus | null;
}) {
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const form = useForm({ hostname: '' });
    // One custom domain per app: the form comes back once it is removed. The free
    // platform address doesn't count.
    const hasCustomDomain = domains.some((domain) => domain.kind === 'custom');

    const add = (event: FormEvent) => {
        event.preventDefault();
        form.post(`/apps/${appUlid}/domains`, {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    };

    return (
        <div className="flex max-w-4xl flex-col gap-6">
            <ul className="divide-y rounded-lg border bg-card">
                {domains.map((domain) => {
                    const state = certificate(domain);

                    return (
                        <li
                            key={domain.ulid}
                            className="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3"
                        >
                            <div className="min-w-0 flex-1">
                                <div className="flex items-center gap-2">
                                    <a
                                        href={`${['issued', 'cloudflare'].includes(domain.certificateStatus) ? 'https' : 'http'}://${domain.hostname}`}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="truncate font-mono text-sm hover:underline"
                                    >
                                        {domain.hostname}
                                    </a>
                                    {domain.kind === 'platform' ? (
                                        <span className="rounded bg-mist px-1.5 py-0.5 text-xs text-muted-foreground dark:bg-accent">
                                            Free address
                                        </span>
                                    ) : null}
                                    {domain.kind === 'custom' &&
                                    domain.behindCloudflare ? (
                                        <span className="rounded bg-mist px-1.5 py-0.5 text-xs text-muted-foreground dark:bg-accent">
                                            Behind Cloudflare
                                        </span>
                                    ) : null}
                                </div>
                                {domain.failureReason ? (
                                    <p className="mt-1 text-sm text-halt">
                                        {domain.failureReason}
                                    </p>
                                ) : null}
                                {domain.kind === 'custom' &&
                                domain.behindCloudflare ? (
                                    <CloudflareAdvice domain={domain} />
                                ) : null}
                                {!domain.verified && !domain.failureReason ? (
                                    <p className="mt-1 text-sm text-muted-foreground">
                                        Add an A record for {domain.hostname}{' '}
                                        pointing to{' '}
                                        <span className="font-mono">
                                            {serverIp}
                                        </span>
                                        , then verify.
                                    </p>
                                ) : null}
                            </div>
                            <StatusDot
                                status={state.tone}
                                label={state.label}
                            />
                            {canManage && domain.kind === 'custom' ? (
                                <div className="flex gap-1">
                                    {!domain.verified ||
                                    domain.certificateStatus === 'failed' ? (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={() =>
                                                router.post(
                                                    `/apps/${appUlid}/domains/${domain.ulid}/verify`,
                                                    {},
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            Verify
                                        </Button>
                                    ) : null}
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        className="text-destructive"
                                        onClick={() => {
                                            if (
                                                confirm(
                                                    `Remove ${domain.hostname}? It stops serving this app.`,
                                                )
                                            ) {
                                                router.delete(
                                                    `/apps/${appUlid}/domains/${domain.ulid}`,
                                                    { preserveScroll: true },
                                                );
                                            }
                                        }}
                                    >
                                        Remove
                                    </Button>
                                </div>
                            ) : null}
                        </li>
                    );
                })}
            </ul>
            <InputError message={errors.hostname} />
            <PlanLimitAlert message={errors.plan} quota={quota} />

            {canManage && !hasCustomDomain ? (
                <form onSubmit={add} className="flex flex-col gap-2">
                    <Label htmlFor="hostname">Add your own domain</Label>
                    <QuotaUsage quota={quota} noun="custom domains" />
                    <div className="flex max-w-lg gap-2">
                        <Input
                            id="hostname"
                            value={form.data.hostname}
                            onChange={(e) =>
                                form.setData('hostname', e.target.value)
                            }
                            placeholder="shop.example.com"
                            className="font-mono text-sm"
                            autoComplete="off"
                            spellCheck={false}
                        />
                        <Button
                            disabled={
                                form.processing || quota?.reached === true
                            }
                        >
                            Add domain
                        </Button>
                    </div>
                </form>
            ) : null}
        </div>
    );
}
