import { useForm } from '@inertiajs/react';
import { Check, Copy, KeyRound } from 'lucide-react';
import { type FormEvent, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

export type ProviderOAuthSettings = {
    digitalocean_client_id: string;
    has_digitalocean_client_secret: boolean;
    digitalocean_client_secret_preview: string;
    digitalocean_configured: boolean;
    digitalocean_callback_url: string;
};

/** Super Admin: the DigitalOcean OAuth app behind "Authorize on DigitalOcean". */
export function ProviderOAuthSettingsPanel({
    settings,
}: {
    settings: ProviderOAuthSettings;
}) {
    const [copied, setCopied] = useState(false);
    const form = useForm({
        digitalocean_client_id: settings.digitalocean_client_id,
        digitalocean_client_secret: '',
        clear_digitalocean_client_secret: false,
    });

    const save = (event: FormEvent) => {
        event.preventDefault();
        form.put('/admin/settings/provider-oauth', {
            preserveScroll: true,
            onSuccess: () =>
                form.setData((prev) => ({
                    ...prev,
                    digitalocean_client_secret: '',
                    clear_digitalocean_client_secret: false,
                })),
        });
    };

    const copy = () => {
        void navigator.clipboard?.writeText(settings.digitalocean_callback_url);
        setCopied(true);
        window.setTimeout(() => setCopied(false), 1800);
    };

    return (
        <section
            aria-labelledby="provider-oauth"
            className="max-w-2xl rounded-lg border bg-card p-5"
        >
            <div className="flex items-start justify-between gap-3 border-b pb-4">
                <div className="flex items-start gap-3">
                    <div className="flex size-9 shrink-0 items-center justify-center rounded-lg border bg-signal/10 text-signal">
                        <KeyRound className="size-4" />
                    </div>
                    <div>
                        <h2
                            id="provider-oauth"
                            className="text-base font-semibold"
                        >
                            Provider authorization (DigitalOcean OAuth)
                        </h2>
                        <p className="mt-0.5 text-xs text-muted-foreground">
                            Lets customers connect DigitalOcean with one click
                            instead of pasting an API token. Register an OAuth
                            app under DigitalOcean → API → OAuth Applications.
                        </p>
                    </div>
                </div>
                <span
                    className={
                        settings.digitalocean_configured
                            ? 'shrink-0 rounded-full bg-emerald-500/10 px-2.5 py-0.5 text-xs font-medium text-emerald-600'
                            : 'shrink-0 rounded-full bg-amber-500/10 px-2.5 py-0.5 text-xs font-medium text-amber-600'
                    }
                >
                    {settings.digitalocean_configured
                        ? 'Configured'
                        : 'Not configured'}
                </span>
            </div>

            <form onSubmit={save} className="mt-4 flex flex-col gap-4">
                <div className="grid gap-1.5">
                    <Label>Callback URL</Label>
                    <div className="flex items-center gap-2 rounded-md border bg-muted/30 px-3 py-2">
                        <code className="min-w-0 flex-1 truncate text-xs">
                            {settings.digitalocean_callback_url}
                        </code>
                        <button
                            type="button"
                            onClick={copy}
                            className="inline-flex shrink-0 items-center gap-1 rounded border bg-card px-2 py-1 text-xs font-medium hover:border-foreground/30"
                        >
                            {copied ? (
                                <Check className="size-3 text-emerald-600" />
                            ) : (
                                <Copy className="size-3" />
                            )}
                            {copied ? 'Copied' : 'Copy'}
                        </button>
                    </div>
                </div>

                <div className="grid gap-4 sm:grid-cols-2">
                    <div className="grid gap-1.5">
                        <Label htmlFor="do_client_id">Client ID</Label>
                        <Input
                            id="do_client_id"
                            value={form.data.digitalocean_client_id}
                            onChange={(e) =>
                                form.setData(
                                    'digitalocean_client_id',
                                    e.target.value,
                                )
                            }
                            autoComplete="off"
                        />
                        <InputError
                            message={form.errors.digitalocean_client_id}
                        />
                    </div>
                    <div className="grid gap-1.5">
                        <div className="flex items-center justify-between">
                            <Label htmlFor="do_client_secret">
                                Client secret
                            </Label>
                            {settings.has_digitalocean_client_secret ? (
                                <span className="text-[11px] text-muted-foreground">
                                    Saved (
                                    {settings.digitalocean_client_secret_preview ||
                                        '••••'}
                                    )
                                </span>
                            ) : null}
                        </div>
                        <Input
                            id="do_client_secret"
                            type="password"
                            value={form.data.digitalocean_client_secret}
                            onChange={(e) =>
                                form.setData(
                                    'digitalocean_client_secret',
                                    e.target.value,
                                )
                            }
                            placeholder={
                                settings.has_digitalocean_client_secret
                                    ? 'Leave blank to keep existing'
                                    : ''
                            }
                            autoComplete="new-password"
                        />
                        <InputError
                            message={form.errors.digitalocean_client_secret}
                        />
                        {settings.has_digitalocean_client_secret ? (
                            <label className="flex items-center gap-2 text-xs text-muted-foreground">
                                <input
                                    type="checkbox"
                                    checked={
                                        form.data
                                            .clear_digitalocean_client_secret
                                    }
                                    onChange={(e) =>
                                        form.setData(
                                            'clear_digitalocean_client_secret',
                                            e.target.checked,
                                        )
                                    }
                                />
                                Remove the saved secret
                            </label>
                        ) : null}
                    </div>
                </div>

                <div>
                    <Button disabled={form.processing}>
                        {form.processing
                            ? 'Saving...'
                            : 'Save authorization settings'}
                    </Button>
                </div>
            </form>
        </section>
    );
}
