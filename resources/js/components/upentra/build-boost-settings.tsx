import { router, useForm } from '@inertiajs/react';
import { Zap } from 'lucide-react';
import { type ComponentProps, type FormEvent, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

export type BuildBoostSettings = {
    enabled: boolean;
    provider: string;
    providers: { value: string; label: string }[];
    price_8gb: string;
    price_16gb: string;
    team_limit: number;
    platform_limit: number;
    bucket_endpoint: string;
    bucket_region: string;
    bucket_name: string;
    bucket_key: string;
    has_bucket_secret: boolean;
    bucket_configured: boolean;
    has_platform_account: boolean;
};

/** Super Admin: Build boost's switch, provider, prices, limits and artifact bucket. */
export function BuildBoostSettingsPanel({
    settings,
    errors,
}: {
    settings: BuildBoostSettings;
    errors: Record<string, string | undefined>;
}) {
    const [testing, setTesting] = useState(false);
    const form = useForm({
        enabled: settings.enabled,
        provider: settings.provider,
        price_8gb: settings.price_8gb,
        price_16gb: settings.price_16gb,
        team_limit: settings.team_limit,
        platform_limit: settings.platform_limit,
        bucket_endpoint: settings.bucket_endpoint,
        bucket_region: settings.bucket_region,
        bucket_name: settings.bucket_name,
        bucket_key: settings.bucket_key,
        bucket_secret: '',
        clear_bucket_secret: false,
    });

    const save = (event: FormEvent) => {
        event.preventDefault();
        form.put('/admin/settings/build-boost', {
            preserveScroll: true,
            onSuccess: () =>
                form.setData((prev) => ({
                    ...prev,
                    bucket_secret: '',
                    clear_bucket_secret: false,
                })),
        });
    };

    const testBucket = () => {
        setTesting(true);
        router.post(
            '/admin/settings/build-boost/test',
            {},
            { preserveScroll: true, onFinish: () => setTesting(false) },
        );
    };

    const field = (
        id: keyof typeof form.data,
        label: string,
        props: Partial<ComponentProps<typeof Input>> = {},
    ) => (
        <div className="grid gap-1.5">
            <Label htmlFor={`bb_${id}`}>{label}</Label>
            <Input
                id={`bb_${id}`}
                value={String(form.data[id])}
                onChange={(e) => form.setData(id, e.target.value as never)}
                autoComplete="off"
                {...props}
            />
            <InputError message={form.errors[id]} />
        </div>
    );

    const ready =
        settings.enabled &&
        settings.bucket_configured &&
        settings.has_platform_account;

    return (
        <section
            aria-labelledby="build-boost"
            className="max-w-2xl rounded-lg border bg-card p-5"
        >
            <div className="flex items-start justify-between gap-3 border-b pb-4">
                <div className="flex items-start gap-3">
                    <div className="flex size-9 shrink-0 items-center justify-center rounded-lg border bg-signal/10 text-signal">
                        <Zap className="size-4" />
                    </div>
                    <div>
                        <h2
                            id="build-boost"
                            className="text-base font-semibold"
                        >
                            Build boost
                        </h2>
                        <p className="mt-0.5 text-xs text-muted-foreground">
                            Builds Node apps on a temporary machine in the
                            platform&apos;s provider account, ships the result
                            to the customer&apos;s server, then deletes the
                            machine. Billed per minute with managed-server
                            usage.
                        </p>
                    </div>
                </div>
                <span
                    className={
                        ready
                            ? 'shrink-0 rounded-full bg-emerald-500/10 px-2.5 py-0.5 text-xs font-medium text-emerald-600'
                            : 'shrink-0 rounded-full bg-amber-500/10 px-2.5 py-0.5 text-xs font-medium text-amber-600'
                    }
                >
                    {ready ? 'On' : 'Off'}
                </span>
            </div>

            {!settings.has_platform_account ? (
                <p className="mt-4 text-xs text-amber-600">
                    Add a platform DigitalOcean or Hetzner account under
                    Providers first: build machines are created there.
                </p>
            ) : null}

            <form onSubmit={save} className="mt-4 flex flex-col gap-4">
                <label className="flex items-center gap-2 text-sm">
                    <input
                        type="checkbox"
                        checked={form.data.enabled}
                        onChange={(e) =>
                            form.setData('enabled', e.target.checked)
                        }
                    />
                    Offer Build boost to plans that include it
                </label>

                <div className="grid gap-4 sm:grid-cols-3">
                    <div className="grid gap-1.5">
                        <Label htmlFor="bb_provider">Provider</Label>
                        <select
                            id="bb_provider"
                            value={form.data.provider}
                            onChange={(e) =>
                                form.setData('provider', e.target.value)
                            }
                            className="h-9 rounded-md border border-input bg-background px-3 text-sm"
                        >
                            {settings.providers.map((p) => (
                                <option key={p.value} value={p.value}>
                                    {p.label}
                                </option>
                            ))}
                        </select>
                        <InputError message={form.errors.provider} />
                    </div>
                    {field('price_8gb', '8 GB, $ per minute', {
                        inputMode: 'decimal',
                    })}
                    {field('price_16gb', '16 GB, $ per minute', {
                        inputMode: 'decimal',
                    })}
                </div>

                <div className="grid gap-4 sm:grid-cols-2">
                    {field('team_limit', 'Machines at once per team', {
                        type: 'number',
                        min: 1,
                    })}
                    {field('platform_limit', 'Machines at once in total', {
                        type: 'number',
                        min: 1,
                    })}
                </div>

                <div className="border-t pt-4">
                    <h3 className="text-sm font-semibold">Artifact bucket</h3>
                    <p className="mt-0.5 text-xs text-muted-foreground">
                        S3-compatible storage (such as Cloudflare R2) that
                        carries each build to the customer&apos;s server.
                        Archives are deleted after each deploy.
                    </p>
                </div>

                <div className="grid gap-4 sm:grid-cols-2">
                    {field('bucket_endpoint', 'Endpoint', {
                        placeholder:
                            'https://<account>.r2.cloudflarestorage.com',
                    })}
                    {field('bucket_region', 'Region', { placeholder: 'auto' })}
                    {field('bucket_name', 'Bucket')}
                    {field('bucket_key', 'Access key ID')}
                    <div className="grid gap-1.5 sm:col-span-2">
                        <div className="flex items-center justify-between">
                            <Label htmlFor="bb_bucket_secret">
                                Secret access key
                            </Label>
                            {settings.has_bucket_secret ? (
                                <span className="text-[11px] text-muted-foreground">
                                    Saved
                                </span>
                            ) : null}
                        </div>
                        <Input
                            id="bb_bucket_secret"
                            type="password"
                            value={form.data.bucket_secret}
                            onChange={(e) =>
                                form.setData('bucket_secret', e.target.value)
                            }
                            placeholder={
                                settings.has_bucket_secret
                                    ? 'Leave blank to keep existing'
                                    : ''
                            }
                            autoComplete="new-password"
                        />
                        <InputError message={form.errors.bucket_secret} />
                        {settings.has_bucket_secret ? (
                            <label className="flex items-center gap-2 text-xs text-muted-foreground">
                                <input
                                    type="checkbox"
                                    checked={form.data.clear_bucket_secret}
                                    onChange={(e) =>
                                        form.setData(
                                            'clear_bucket_secret',
                                            e.target.checked,
                                        )
                                    }
                                />
                                Remove the saved secret
                            </label>
                        ) : null}
                    </div>
                </div>

                <InputError message={errors.bucket} />

                <div className="flex flex-wrap gap-2">
                    <Button disabled={form.processing}>
                        {form.processing ? 'Saving...' : 'Save Build boost'}
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        disabled={testing || !settings.bucket_configured}
                        onClick={testBucket}
                    >
                        {testing ? 'Testing...' : 'Test bucket'}
                    </Button>
                </div>
            </form>
        </section>
    );
}
