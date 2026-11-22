import { Head, Link, useForm } from '@inertiajs/react';
import { KeyRound } from 'lucide-react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { memoryLabel } from '@/components/upentra/template-card';
import { TemplateIcon } from '@/components/upentra/template-icon';
import type { InstallServer, TemplateDetail } from '@/types/marketplace';

export default function InstallTemplate({
    template,
    servers,
    can,
}: {
    template: TemplateDetail;
    servers: InstallServer[];
    can: { install: boolean };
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

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(`/marketplace/${template.slug}/install`);
    };

    return (
        <>
            <Head title={`Install ${template.name}`} />
            <div className="flex max-w-2xl flex-1 flex-col gap-8 p-6 lg:p-8">
                <header className="flex items-start gap-4">
                    <span className="flex size-12 shrink-0 items-center justify-center rounded-[10px] border bg-card">
                        <TemplateIcon icon={template.icon} />
                    </span>
                    <div>
                        <h1 className="text-3xl font-semibold tracking-tight">
                            {template.name}
                        </h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            {template.categoryLabel} · version{' '}
                            {template.version} · needs{' '}
                            {memoryLabel(template.minRamMb)} memory
                        </p>
                        <p className="mt-3">{template.description}</p>
                    </div>
                </header>

                {!can.install ? (
                    <p className="text-muted-foreground">
                        Ask a team owner, admin or developer to install apps.
                    </p>
                ) : servers.length === 0 ? (
                    <div className="rounded-lg border border-dashed p-5">
                        <p className="font-medium">
                            You need a ready server first
                        </p>
                        <p className="mt-1 text-muted-foreground">
                            Apps run on one of your servers.
                        </p>
                        <Button asChild className="mt-3">
                            <Link href="/servers/create">Add server</Link>
                        </Button>
                    </div>
                ) : (
                    <form onSubmit={submit} className="flex flex-col gap-6">
                        <fieldset className="flex flex-col gap-2">
                            <legend className="mb-2 text-base font-semibold">
                                Server
                            </legend>
                            {servers.map((s) => (
                                <label
                                    key={s.ulid}
                                    className="flex items-center gap-3 rounded-md border bg-card px-3 py-2 has-[:disabled]:opacity-60"
                                >
                                    <input
                                        type="radio"
                                        name="server"
                                        value={s.ulid}
                                        checked={form.data.server === s.ulid}
                                        disabled={!s.enoughMemory}
                                        onChange={() =>
                                            form.setData('server', s.ulid)
                                        }
                                        className="accent-[var(--signal)]"
                                    />
                                    <span className="flex-1 font-medium">
                                        {s.name}
                                    </span>
                                    <span className="text-xs text-muted-foreground">
                                        {s.memoryMb === null
                                            ? 'Memory unknown'
                                            : `${memoryLabel(s.memoryMb)} memory`}
                                        {s.enoughMemory ? '' : ' · too small'}
                                    </span>
                                </label>
                            ))}
                            <InputError message={errors.server} />
                        </fieldset>

                        <div className="grid gap-2">
                            <Label htmlFor="name">App name</Label>
                            <Input
                                id="name"
                                value={form.data.name}
                                onChange={(e) =>
                                    form.setData(
                                        'name',
                                        e.target.value.toLowerCase(),
                                    )
                                }
                                className="max-w-xs"
                                autoComplete="off"
                                spellCheck={false}
                            />
                            <InputError message={errors.name} />
                        </div>

                        {template.inputs.map((input) => (
                            <div key={input.key} className="grid gap-2">
                                <Label htmlFor={`value-${input.key}`}>
                                    {input.label}
                                    {input.required ? '' : ' (optional)'}
                                </Label>
                                <Input
                                    id={`value-${input.key}`}
                                    type={
                                        input.key.endsWith('EMAIL')
                                            ? 'email'
                                            : 'text'
                                    }
                                    value={form.data.values[input.key] ?? ''}
                                    onChange={(e) =>
                                        form.setData('values', {
                                            ...form.data.values,
                                            [input.key]: e.target.value,
                                        })
                                    }
                                    className="max-w-md"
                                    autoComplete="off"
                                />
                                <InputError
                                    message={errors[`values.${input.key}`]}
                                />
                            </div>
                        ))}

                        {template.generated.length > 0 ? (
                            <div className="flex gap-3 rounded-lg border bg-card p-4 text-sm">
                                <KeyRound
                                    aria-hidden
                                    className="mt-0.5 size-4 shrink-0 text-muted-foreground"
                                />
                                <div>
                                    <p className="font-medium">
                                        Generated for you
                                    </p>
                                    <p className="mt-1 text-muted-foreground">
                                        {template.generated.join(', ')}. They're
                                        stored encrypted; find them in the app's
                                        Environment tab.
                                    </p>
                                </div>
                            </div>
                        ) : null}

                        <div>
                            <Button disabled={form.processing || !firstFit}>
                                Install {template.name}
                            </Button>
                        </div>
                    </form>
                )}
            </div>
        </>
    );
}

InstallTemplate.layout = {
    breadcrumbs: [{ title: 'Marketplace', href: '/marketplace' }],
};
