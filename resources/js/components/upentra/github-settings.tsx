import { useForm } from '@inertiajs/react';
import { Check, Copy, Github } from 'lucide-react';
import { type FormEvent, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

export type GitHubSettings = {
    client_id: string;
    has_client_secret: boolean;
    client_secret_preview: string;
    env_client_id: string | null;
    configured: boolean;
    sign_in_enabled: boolean;
    repositories_enabled: boolean;
    callback_url: string;
    homepage_url: string;
};

function CopyField({ label, value }: { label: string; value: string }) {
    const [copied, setCopied] = useState(false);

    const copy = () => {
        void navigator.clipboard?.writeText(value);
        setCopied(true);
        window.setTimeout(() => setCopied(false), 1800);
    };

    return (
        <div className="grid gap-1.5">
            <Label>{label}</Label>
            <div className="flex items-center gap-2 rounded-md border bg-muted/30 px-3 py-2">
                <code className="min-w-0 flex-1 truncate text-xs">{value}</code>
                <button
                    type="button"
                    onClick={copy}
                    aria-label={`Copy ${label}`}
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
    );
}

/** Super Admin: the GitHub OAuth app behind "Connect GitHub" and "Continue with GitHub". */
export function GitHubSettingsPanel({
    settings,
}: {
    settings: GitHubSettings;
}) {
    const form = useForm({
        client_id: settings.client_id,
        client_secret: '',
        clear_client_secret: false,
        sign_in_enabled: settings.sign_in_enabled,
        repositories_enabled: settings.repositories_enabled,
    });

    const save = (event: FormEvent) => {
        event.preventDefault();
        form.put('/admin/settings/github', {
            preserveScroll: true,
            onSuccess: () =>
                form.setData((prev) => ({
                    ...prev,
                    client_secret: '',
                    clear_client_secret: false,
                })),
        });
    };

    const toggles = [
        {
            name: 'repositories_enabled' as const,
            label: 'Allow connecting GitHub for repositories',
            description:
                'The “Connect GitHub” button on the New app page. Upentra asks for repo and webhook access and adds a deploy key and push webhook to the repository picked.',
        },
        {
            name: 'sign_in_enabled' as const,
            label: 'Allow sign in and sign up with GitHub',
            description:
                'Shows “Continue with GitHub” on the login and register pages. It only reads the profile and verified email, so people still connect GitHub separately to deploy repositories.',
        },
    ];

    return (
        <section
            aria-labelledby="github-oauth"
            className="max-w-2xl rounded-lg border bg-card p-5"
        >
            <div className="flex items-start justify-between gap-3 border-b pb-4">
                <div className="flex items-start gap-3">
                    <div className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-foreground text-background">
                        <Github className="size-4" />
                    </div>
                    <div>
                        <h2 id="github-oauth" className="text-base font-semibold">
                            GitHub OAuth app
                        </h2>
                        <p className="mt-0.5 text-xs text-muted-foreground">
                            Register one on GitHub under Settings → Developer
                            settings → OAuth Apps → New OAuth App, using the
                            URLs below. Values saved here override
                            GITHUB_CLIENT_ID and GITHUB_CLIENT_SECRET in .env.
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
                    {settings.configured ? 'Configured' : 'Not configured'}
                </span>
            </div>

            <form onSubmit={save} className="mt-4 flex flex-col gap-5">
                <div className="grid gap-3">
                    <CopyField
                        label="Homepage URL"
                        value={settings.homepage_url}
                    />
                    <CopyField
                        label="Authorization callback URL"
                        value={settings.callback_url}
                    />
                    <p className="text-xs text-muted-foreground">
                        Connecting repositories and signing in both come back
                        to this one callback URL.
                    </p>
                </div>

                {settings.env_client_id ? (
                    <p className="rounded-md border bg-muted/30 px-3 py-2 text-xs text-muted-foreground">
                        Using the OAuth app from .env (client ID{' '}
                        <code>{settings.env_client_id}</code>). Save a client ID
                        and secret here to replace it.
                    </p>
                ) : null}

                <div className="grid gap-4 sm:grid-cols-2">
                    <div className="grid gap-1.5">
                        <Label htmlFor="github_client_id">Client ID</Label>
                        <Input
                            id="github_client_id"
                            value={form.data.client_id}
                            onChange={(e) =>
                                form.setData('client_id', e.target.value)
                            }
                            autoComplete="off"
                            placeholder="Ov23li…"
                        />
                        <InputError message={form.errors.client_id} />
                    </div>
                    <div className="grid gap-1.5">
                        <div className="flex items-center justify-between">
                            <Label htmlFor="github_client_secret">
                                Client secret
                            </Label>
                            {settings.has_client_secret ? (
                                <span className="text-[11px] text-muted-foreground">
                                    Saved (
                                    {settings.client_secret_preview || '••••'})
                                </span>
                            ) : null}
                        </div>
                        <Input
                            id="github_client_secret"
                            type="password"
                            value={form.data.client_secret}
                            onChange={(e) =>
                                form.setData('client_secret', e.target.value)
                            }
                            placeholder={
                                settings.has_client_secret
                                    ? 'Leave blank to keep existing'
                                    : ''
                            }
                            autoComplete="new-password"
                        />
                        <InputError message={form.errors.client_secret} />
                        {settings.has_client_secret ? (
                            <label className="flex items-center gap-2 text-xs text-muted-foreground">
                                <input
                                    type="checkbox"
                                    checked={form.data.clear_client_secret}
                                    onChange={(e) =>
                                        form.setData(
                                            'clear_client_secret',
                                            e.target.checked,
                                        )
                                    }
                                />
                                Remove the saved secret
                            </label>
                        ) : null}
                    </div>
                </div>

                <div className="grid gap-3 border-t pt-4">
                    {toggles.map((toggle) => (
                        <div key={toggle.name} className="flex items-start gap-3">
                            <Checkbox
                                id={`github_${toggle.name}`}
                                checked={form.data[toggle.name]}
                                onCheckedChange={(checked) =>
                                    form.setData(toggle.name, checked === true)
                                }
                                className="mt-0.5"
                            />
                            <div className="grid gap-0.5">
                                <Label
                                    htmlFor={`github_${toggle.name}`}
                                    className="font-medium"
                                >
                                    {toggle.label}
                                </Label>
                                <p className="text-xs text-muted-foreground">
                                    {toggle.description}
                                </p>
                                <InputError message={form.errors[toggle.name]} />
                            </div>
                        </div>
                    ))}
                </div>

                <div>
                    <Button disabled={form.processing}>
                        {form.processing ? 'Saving...' : 'Save GitHub settings'}
                    </Button>
                </div>
            </form>
        </section>
    );
}
