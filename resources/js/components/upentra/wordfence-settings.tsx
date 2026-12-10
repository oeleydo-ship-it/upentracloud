import { router, useForm } from '@inertiajs/react';
import { RefreshCw, ShieldAlert } from 'lucide-react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

export type WordfenceSettings = {
    hasKey: boolean;
    syncedAt: string | null;
    count: number | null;
    error: string | null;
    advisories: number;
};

/** Super Admin: the Wordfence Intelligence key that WordPress vulnerability scans depend on. */
export function WordfenceSettingsPanel({
    settings,
}: {
    settings: WordfenceSettings;
}) {
    const form = useForm({ api_key: '', clear: false });

    const save = (event: FormEvent) => {
        event.preventDefault();
        form.put('/admin/settings/wordfence', {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    };

    const remove = () => {
        form.transform(() => ({ api_key: '', clear: true }));
        form.put('/admin/settings/wordfence', {
            preserveScroll: true,
            onFinish: () => form.transform((d) => d),
        });
    };

    const sync = () => {
        router.post(
            '/admin/settings/wordfence/sync',
            {},
            { preserveScroll: true },
        );
    };

    return (
        <section
            aria-labelledby="wordfence-settings"
            className="max-w-2xl rounded-lg border bg-card p-5"
        >
            <div className="flex items-start gap-3 border-b pb-4">
                <ShieldAlert className="mt-0.5 size-5 text-primary" />
                <div>
                    <h2 id="wordfence-settings" className="font-semibold">
                        WordPress vulnerability data
                    </h2>
                    <p className="text-sm text-muted-foreground">
                        WordPress Security matches installed versions against
                        the Wordfence Intelligence feed. Get a free API key at
                        wordfence.com (Wordfence Central → Settings).
                    </p>
                </div>
            </div>

            <dl className="grid grid-cols-[10rem_1fr] gap-y-1 py-4 text-sm">
                <dt className="text-muted-foreground">API key</dt>
                <dd>{settings.hasKey ? 'Saved' : 'Not set'}</dd>
                <dt className="text-muted-foreground">Advisories</dt>
                <dd>{settings.advisories.toLocaleString()}</dd>
                <dt className="text-muted-foreground">Last sync</dt>
                <dd>
                    {settings.syncedAt
                        ? new Date(settings.syncedAt).toLocaleString()
                        : 'Never'}
                </dd>
            </dl>
            {settings.error ? (
                <p className="mb-4 rounded-md border border-halt/40 bg-halt/10 p-3 text-sm">
                    {settings.error}
                </p>
            ) : null}

            <form onSubmit={save} className="flex flex-col gap-3">
                <div className="flex flex-col gap-1.5">
                    <Label htmlFor="wordfence-api-key">
                        {settings.hasKey ? 'Replace API key' : 'API key'}
                    </Label>
                    <Input
                        id="wordfence-api-key"
                        type="password"
                        autoComplete="off"
                        value={form.data.api_key}
                        onChange={(e) =>
                            form.setData('api_key', e.target.value)
                        }
                    />
                    <InputError message={form.errors.api_key} />
                </div>
                <div className="flex flex-wrap gap-2">
                    <Button
                        type="submit"
                        disabled={form.processing || form.data.api_key === ''}
                    >
                        Save key
                    </Button>
                    {settings.hasKey ? (
                        <>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={sync}
                            >
                                <RefreshCw className="size-3.5" />
                                Sync now
                            </Button>
                            <Button
                                type="button"
                                variant="ghost"
                                onClick={remove}
                                disabled={form.processing}
                            >
                                Remove key
                            </Button>
                        </>
                    ) : null}
                </div>
                <p className="text-xs text-muted-foreground">
                    The feed syncs daily at 04:10. Vulnerability data © Defiant
                    Inc.; CVE identifiers © The MITRE Corporation.
                </p>
            </form>
        </section>
    );
}
