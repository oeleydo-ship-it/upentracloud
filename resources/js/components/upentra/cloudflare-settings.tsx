import { router, useForm } from '@inertiajs/react';
import { Cloud, PlugZap, ShieldCheck } from 'lucide-react';
import { type FormEvent, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

export type CloudflareSettings = {
    base_domain: string;
    zone_id: string;
    proxied: boolean;
    has_api_token: boolean;
    configured: boolean;
    /** Set in .env (PLATFORM_DOMAIN + CLOUDFLARE_API_TOKEN) rather than here. */
    env_domain: string | null;
    has_origin_certificate: boolean;
};

/** Super Admin: free app addresses under the platform's own Cloudflare domain instead of sslip.io. */
export function CloudflareSettingsPanel({
    settings,
}: {
    settings: CloudflareSettings;
}) {
    const [testing, setTesting] = useState(false);
    const [issuing, setIssuing] = useState(false);
    const form = useForm({
        base_domain: settings.base_domain,
        api_token: '',
        zone_id: settings.zone_id,
        proxied: settings.proxied,
    });

    const save = (event: FormEvent) => {
        event.preventDefault();
        form.put('/admin/settings/cloudflare', {
            preserveScroll: true,
            onSuccess: () => form.setData('api_token', ''),
        });
    };

    const test = () => {
        form.clearErrors();
        router.post('/admin/settings/cloudflare/test', form.data, {
            preserveScroll: true,
            preserveState: true,
            onStart: () => setTesting(true),
            onFinish: () => setTesting(false),
            onError: (errors) => form.setError(errors as never),
        });
    };

    const issueOrigin = () => {
        router.post(
            '/admin/settings/cloudflare/origin-certificate',
            {},
            {
                preserveScroll: true,
                onStart: () => setIssuing(true),
                onFinish: () => setIssuing(false),
                onError: (errors) => form.setError(errors as never),
            },
        );
    };

    const domain = form.data.base_domain.trim() || 'apps.example.com';
    const example = `shop-a1b2c3.${domain}`;
    const proxiedNow =
        settings.configured &&
        settings.proxied &&
        settings.has_origin_certificate;

    return (
        <section
            aria-labelledby="cloudflare-settings"
            className="max-w-2xl rounded-lg border bg-card p-5"
        >
            <div className="flex items-start justify-between gap-3 border-b pb-4">
                <div className="flex items-start gap-3">
                    <div className="flex size-9 shrink-0 items-center justify-center rounded-lg border bg-signal/10 text-signal">
                        <Cloud className="size-4" />
                    </div>
                    <div>
                        <h2
                            id="cloudflare-settings"
                            className="text-base font-semibold"
                        >
                            Free app addresses (Cloudflare)
                        </h2>
                        <p className="mt-0.5 text-xs text-muted-foreground">
                            Give every new app an address under your own domain,
                            like <code>{example}</code>, with its DNS record
                            managed in Cloudflare. Without it, new apps get a{' '}
                            <code>sslip.io</code> address. Existing apps keep
                            the address they have.
                        </p>
                    </div>
                </div>
                <span
                    className={
                        settings.configured
                            ? 'shrink-0 rounded-full bg-emerald-500/10 px-2.5 py-0.5 text-xs font-medium text-emerald-600'
                            : 'shrink-0 rounded-full bg-amber-500/10 px-2.5 py-0.5 text-xs font-medium text-amber-600'
                    }
                >
                    {settings.configured ? 'Active' : 'Using sslip.io'}
                </span>
            </div>

            {settings.env_domain ? (
                <p className="mt-4 rounded-md border bg-muted/30 px-3 py-2 text-xs text-muted-foreground">
                    Currently set from the server’s <code>.env</code> for{' '}
                    <code>{settings.env_domain}</code>. Saving here takes over
                    from it.
                </p>
            ) : null}

            <form onSubmit={save} className="mt-4 flex flex-col gap-4">
                <div className="grid gap-1.5">
                    <Label htmlFor="cf_base_domain">Base domain</Label>
                    <Input
                        id="cf_base_domain"
                        value={form.data.base_domain}
                        onChange={(e) =>
                            form.setData('base_domain', e.target.value)
                        }
                        placeholder="apps.example.com"
                        autoComplete="off"
                        spellCheck={false}
                    />
                    <p className="text-xs text-muted-foreground">
                        A domain (or subdomain) in your Cloudflare account.
                        Leave empty and save to go back to sslip.io.
                    </p>
                    <InputError message={form.errors.base_domain} />
                </div>

                <div className="grid gap-4 sm:grid-cols-2">
                    <div className="grid gap-1.5">
                        <div className="flex items-center justify-between">
                            <Label htmlFor="cf_api_token">API token</Label>
                            {settings.has_api_token ? (
                                <span className="text-[11px] text-muted-foreground">
                                    Saved (hidden)
                                </span>
                            ) : null}
                        </div>
                        <Input
                            id="cf_api_token"
                            type="password"
                            value={form.data.api_token}
                            onChange={(e) =>
                                form.setData('api_token', e.target.value)
                            }
                            placeholder={
                                settings.has_api_token
                                    ? 'Leave blank to keep the saved token'
                                    : ''
                            }
                            autoComplete="new-password"
                        />
                        <p className="text-xs text-muted-foreground">
                            Needs Zone → DNS → Edit, plus SSL and Certificates →
                            Edit for the proxy.
                        </p>
                        <InputError message={form.errors.api_token} />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="cf_zone_id">Zone ID (optional)</Label>
                        <Input
                            id="cf_zone_id"
                            value={form.data.zone_id}
                            onChange={(e) =>
                                form.setData('zone_id', e.target.value)
                            }
                            placeholder="Found from the domain"
                            autoComplete="off"
                            spellCheck={false}
                            className="font-mono text-xs"
                        />
                        <p className="text-xs text-muted-foreground">
                            Leave empty to look it up from the base domain.
                        </p>
                        <InputError message={form.errors.zone_id} />
                    </div>
                </div>

                <label className="flex items-start gap-3 rounded-md border px-3 py-2.5">
                    <input
                        type="checkbox"
                        className="mt-0.5"
                        checked={form.data.proxied}
                        onChange={(e) =>
                            form.setData('proxied', e.target.checked)
                        }
                    />
                    <span className="text-sm">
                        <span className="font-medium">
                            Proxy through Cloudflare
                        </span>
                        <span className="mt-0.5 block text-xs text-muted-foreground">
                            On: HTTPS comes from Cloudflare’s edge and servers
                            use a Cloudflare origin certificate (needs the
                            certificate below). Off, or until it exists:
                            DNS-only records and a Let’s Encrypt certificate per
                            app, as with sslip.io.
                        </span>
                    </span>
                </label>

                {settings.configured && settings.proxied ? (
                    <div className="flex items-center justify-between gap-3 rounded-md border bg-muted/20 px-3 py-2.5">
                        <div className="flex items-start gap-2 text-xs">
                            <ShieldCheck
                                className={
                                    settings.has_origin_certificate
                                        ? 'mt-0.5 size-4 text-emerald-600'
                                        : 'mt-0.5 size-4 text-amber-600'
                                }
                            />
                            <span>
                                <span className="font-medium text-foreground">
                                    Origin certificate:{' '}
                                    {settings.has_origin_certificate
                                        ? 'ready'
                                        : 'missing'}
                                </span>
                                <span className="block text-muted-foreground">
                                    {proxiedNow
                                        ? 'New apps are proxied through Cloudflare.'
                                        : 'Getting one sets the zone’s SSL mode to Full (strict). Until then new apps use DNS-only + Let’s Encrypt.'}
                                </span>
                            </span>
                        </div>
                        {!settings.has_origin_certificate ? (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                disabled={issuing}
                                onClick={issueOrigin}
                            >
                                {issuing ? 'Requesting...' : 'Get certificate'}
                            </Button>
                        ) : null}
                    </div>
                ) : null}
                <InputError
                    message={(form.errors as Record<string, string>).origin}
                />

                <div className="flex flex-wrap gap-2">
                    <Button disabled={form.processing}>
                        {form.processing ? 'Checking...' : 'Save Cloudflare'}
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        disabled={testing || form.processing}
                        onClick={test}
                    >
                        <PlugZap className="size-4" />
                        {testing ? 'Testing...' : 'Test connection'}
                    </Button>
                </div>
            </form>
        </section>
    );
}
