import { Head, Link, useForm } from '@inertiajs/react';
import {
    ArrowLeft,
    CheckCircle2,
    Database,
    Globe,
    KeyRound,
    Rocket,
    Server as ServerIcon,
    ShieldCheck,
} from 'lucide-react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { memoryLabel } from '@/components/upentra/template-card';
import {
    PlanLimitAlert,
    type QuotaStatus,
} from '@/components/upentra/plan-limit-alert';
import { TemplateIcon } from '@/components/upentra/template-icon';
import type { InstallServer, TemplateDetail } from '@/types/marketplace';

export default function InstallTemplate({
    template,
    servers,
    can,
    quota,
}: {
    template: TemplateDetail;
    servers: InstallServer[];
    can: { install: boolean };
    quota?: QuotaStatus;
}) {
    const firstFit = servers.find((s) => s.enoughMemory);
    const form = useForm({
        server: firstFit?.ulid ?? '',
        name: template.slug,
        values: Object.fromEntries(
            template.inputs.map((i) => [i.key, i.default ?? '']),
        ) as Record<string, string>,
    });
    const errors = form.errors as Record<string, string | undefined>;
    const selectedServer = servers.find((s) => s.ulid === form.data.server);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(`/marketplace/${template.slug}/install`);
    };

    return (
        <>
            <Head title={`Install ${template.name}`} />
            <div className="mx-auto flex w-full max-w-[1440px] flex-1 flex-col gap-6 p-6 lg:p-8">
                <div>
                    <Link
                        href="/marketplace"
                        className="inline-flex items-center gap-1.5 text-xs font-medium text-muted-foreground transition-colors hover:text-foreground"
                    >
                        <ArrowLeft className="size-3.5" />
                        Back to Marketplace
                    </Link>
                </div>

                {/* HERO HEADER */}
                <header className="flex flex-wrap items-start gap-5 rounded-xl border bg-card p-6 shadow-2xs">
                    <span className="flex size-16 shrink-0 items-center justify-center rounded-xl border bg-primary/5 text-primary">
                        <TemplateIcon
                            icon={template.icon}
                            slug={template.slug}
                            className="size-12"
                        />
                    </span>
                    <div className="min-w-0 flex-1">
                        <div className="flex flex-wrap items-center gap-2.5">
                            <h1 className="text-2xl font-bold tracking-tight lg:text-3xl">
                                {template.name}
                            </h1>
                            <span className="rounded-full bg-primary/10 px-2.5 py-0.5 text-xs font-semibold text-primary">
                                {template.categoryLabel}
                            </span>
                            <span className="rounded-full border bg-muted/40 px-2.5 py-0.5 font-mono text-xs text-muted-foreground">
                                v{template.version}
                            </span>
                            <span className="rounded-full border bg-muted/40 px-2.5 py-0.5 text-xs text-muted-foreground">
                                Min {memoryLabel(template.minRamMb)} RAM
                            </span>
                        </div>
                        <p className="mt-2 max-w-3xl text-sm leading-relaxed text-muted-foreground">
                            {template.description}
                        </p>
                    </div>
                </header>

                {can.install && quota?.reached ? (
                    <PlanLimitAlert quota={quota} />
                ) : null}

                {!can.install ? (
                    <div className="rounded-xl border bg-card p-6 text-sm text-muted-foreground">
                        Ask a team owner, admin or developer to install
                        Marketplace apps.
                    </div>
                ) : servers.length === 0 ? (
                    <div className="rounded-xl border border-dashed bg-card p-8 text-center">
                        <p className="text-base font-semibold">
                            You need a ready server first
                        </p>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Provision a cloud server or connect an Ubuntu 24.04
                            server before installing {template.name}.
                        </p>
                        <Button asChild className="mt-4 rounded-full px-5">
                            <Link href="/servers/create">Add Server</Link>
                        </Button>
                    </div>
                ) : (
                    <form
                        onSubmit={submit}
                        className="grid items-start gap-6 lg:grid-cols-[1.5fr_1fr]"
                    >
                        {/* LEFT COLUMN: SERVER & APP CONFIG */}
                        <div className="flex flex-col gap-6">
                            {/* 1. CHOOSE TARGET SERVER */}
                            <section className="rounded-xl border bg-card p-6 shadow-2xs">
                                <h2 className="flex items-center gap-2 text-base font-semibold">
                                    <ServerIcon className="size-4 text-primary" />
                                    1. Choose Target Server
                                </h2>
                                <p className="mt-1 text-xs text-muted-foreground">
                                    Select a ready server with at least{' '}
                                    {memoryLabel(template.minRamMb)} RAM.
                                </p>

                                <div className="mt-4 grid gap-3 sm:grid-cols-2">
                                    {servers.map((s) => {
                                        const active =
                                            form.data.server === s.ulid;
                                        return (
                                            <label
                                                key={s.ulid}
                                                className={`relative flex cursor-pointer items-start gap-3 rounded-xl border p-4 transition-all has-[:disabled]:cursor-not-allowed has-[:disabled]:opacity-50 ${
                                                    active
                                                        ? 'border-primary bg-primary/5 ring-1 ring-primary'
                                                        : 'hover:border-primary/40 hover:bg-muted/20'
                                                }`}
                                            >
                                                <input
                                                    type="radio"
                                                    name="server"
                                                    value={s.ulid}
                                                    checked={active}
                                                    disabled={!s.enoughMemory}
                                                    onChange={() =>
                                                        form.setData(
                                                            'server',
                                                            s.ulid,
                                                        )
                                                    }
                                                    className="sr-only"
                                                />
                                                <div className="mt-0.5 rounded-lg bg-primary/10 p-2 text-primary">
                                                    <ServerIcon className="size-4" />
                                                </div>
                                                <div className="min-w-0 flex-1">
                                                    <div className="flex items-center justify-between gap-2">
                                                        <span className="truncate font-semibold">
                                                            {s.name}
                                                        </span>
                                                        {active ? (
                                                            <CheckCircle2 className="size-4 shrink-0 text-primary" />
                                                        ) : null}
                                                    </div>
                                                    <div className="mt-1 text-xs text-muted-foreground">
                                                        {s.memoryMb === null
                                                            ? 'Memory unknown'
                                                            : `${memoryLabel(s.memoryMb)} RAM`}
                                                        {s.enoughMemory
                                                            ? ' · Ready'
                                                            : ' · Too small'}
                                                    </div>
                                                </div>
                                            </label>
                                        );
                                    })}
                                </div>
                                <InputError
                                    message={errors.server}
                                    className="mt-2"
                                />
                            </section>

                            {/* 2. CONFIGURE APPLICATION */}
                            <section className="rounded-xl border bg-card p-6 shadow-2xs">
                                <h2 className="text-base font-semibold">
                                    2. Configure {template.name}
                                </h2>
                                <p className="mt-1 text-xs text-muted-foreground">
                                    Customize the app name and initial setup
                                    options.
                                </p>

                                <div className="mt-5 flex flex-col gap-5">
                                    <div className="grid gap-2">
                                        <Label htmlFor="name">
                                            Application Name
                                        </Label>
                                        <Input
                                            id="name"
                                            value={form.data.name}
                                            onChange={(e) =>
                                                form.setData(
                                                    'name',
                                                    e.target.value.toLowerCase(),
                                                )
                                            }
                                            className="font-mono text-sm"
                                            autoComplete="off"
                                            spellCheck={false}
                                        />
                                        <p className="text-xs text-muted-foreground">
                                            Lowercase letters, numbers, and
                                            dashes. Used for the Nginx config
                                            and default URL.
                                        </p>
                                        <InputError message={errors.name} />
                                    </div>

                                    {template.inputs.map((input) => (
                                        <div
                                            key={input.key}
                                            className="grid gap-2"
                                        >
                                            <Label
                                                htmlFor={`value-${input.key}`}
                                            >
                                                {input.label}
                                                {input.required
                                                    ? ''
                                                    : ' (optional)'}
                                            </Label>
                                            <Input
                                                id={`value-${input.key}`}
                                                type={
                                                    input.key.endsWith('EMAIL')
                                                        ? 'email'
                                                        : 'text'
                                                }
                                                value={
                                                    form.data.values[
                                                        input.key
                                                    ] ?? ''
                                                }
                                                onChange={(e) =>
                                                    form.setData('values', {
                                                        ...form.data.values,
                                                        [input.key]:
                                                            e.target.value,
                                                    })
                                                }
                                                autoComplete="off"
                                            />
                                            <InputError
                                                message={
                                                    errors[
                                                        `values.${input.key}`
                                                    ]
                                                }
                                            />
                                        </div>
                                    ))}
                                </div>
                            </section>
                        </div>

                        {/* RIGHT COLUMN: SUMMARY & INSTALL */}
                        <aside className="flex flex-col gap-6 lg:sticky lg:top-6">
                            <section className="rounded-xl border bg-card p-6 shadow-2xs">
                                <h2 className="text-base font-semibold">
                                    Deployment Summary
                                </h2>

                                <dl className="mt-4 space-y-2.5 border-b pb-4 text-xs">
                                    <div className="flex items-center justify-between gap-2">
                                        <dt className="text-muted-foreground">
                                            Stack
                                        </dt>
                                        <dd className="font-medium">
                                            {template.name} {template.version}
                                        </dd>
                                    </div>
                                    <div className="flex items-center justify-between gap-2">
                                        <dt className="text-muted-foreground">
                                            Target Server
                                        </dt>
                                        <dd className="font-medium">
                                            {selectedServer?.name ?? '—'}
                                        </dd>
                                    </div>
                                    <div className="flex items-center justify-between gap-2">
                                        <dt className="text-muted-foreground">
                                            App Name
                                        </dt>
                                        <dd className="font-mono font-medium">
                                            {form.data.name || '—'}
                                        </dd>
                                    </div>
                                </dl>

                                <div className="mt-4 space-y-3 text-xs">
                                    <div className="font-semibold text-foreground">
                                        Auto-Configured for You
                                    </div>
                                    <div className="flex items-start gap-2 text-muted-foreground">
                                        <ShieldCheck className="mt-0.5 size-3.5 shrink-0 text-emerald-600 dark:text-emerald-400" />
                                        <span>
                                            Isolated Docker Compose project with
                                            persistent volumes
                                        </span>
                                    </div>
                                    <div className="flex items-start gap-2 text-muted-foreground">
                                        <Globe className="mt-0.5 size-3.5 shrink-0 text-primary" />
                                        <span>
                                            Automatic Nginx reverse proxy &amp;
                                            Let&apos;s Encrypt HTTPS
                                        </span>
                                    </div>
                                    <div className="flex items-start gap-2 text-muted-foreground">
                                        <Database className="mt-0.5 size-3.5 shrink-0 text-primary" />
                                        <span>
                                            Database host, name, user &amp;
                                            credentials auto-saved to
                                            Environment
                                        </span>
                                    </div>
                                    {template.generated.length > 0 ? (
                                        <div className="flex items-start gap-2 text-muted-foreground">
                                            <KeyRound className="mt-0.5 size-3.5 shrink-0 text-amber-500" />
                                            <span>
                                                Encrypted secrets generated:{' '}
                                                {template.generated.join(', ')}
                                            </span>
                                        </div>
                                    ) : null}
                                </div>

                                <PlanLimitAlert
                                    message={errors.plan}
                                    className="mt-4"
                                />

                                <div className="mt-6">
                                    <Button
                                        type="submit"
                                        className="w-full rounded-full"
                                        disabled={form.processing || !firstFit}
                                    >
                                        <Rocket className="mr-2 size-4" />
                                        {form.processing
                                            ? `Installing ${template.name}…`
                                            : `Install ${template.name}`}
                                    </Button>
                                </div>
                            </section>
                        </aside>
                    </form>
                )}
            </div>
        </>
    );
}

InstallTemplate.layout = {
    breadcrumbs: [{ title: 'Marketplace', href: '/marketplace' }],
};
