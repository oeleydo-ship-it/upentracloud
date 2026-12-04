import { Head, router, useForm, usePage } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { TEMPLATE_ICONS } from '@/components/upentra/template-icon';
import type { Option } from '@/types/apps';
import type { TemplateVariable } from '@/types/marketplace';

type TemplateForm = {
    id: number;
    name: string;
    slug: string;
    icon: string | null;
    category: string;
    description: string;
    version: string;
    web_port: number;
    min_ram_mb: number;
    ready_path: string;
    ready_timeout: number;
    is_active: boolean;
    environment_variables: TemplateVariable[];
    docker_template: string;
    installed: boolean;
    updateAvailable: boolean;
};

const selectClass = 'h-9 rounded-md border border-input bg-card px-2';

export default function EditTemplate({
    template,
    categories,
}: {
    template: TemplateForm | null;
    categories: Option[];
}) {
    const form = useForm({
        name: template?.name ?? '',
        slug: template?.slug ?? '',
        icon: template?.icon ?? 'box',
        category: template?.category ?? categories[0]?.value ?? '',
        description: template?.description ?? '',
        version: template?.version ?? '',
        web_port: template?.web_port ?? 80,
        min_ram_mb: template?.min_ram_mb ?? 512,
        ready_path: template?.ready_path ?? '/',
        ready_timeout: template?.ready_timeout ?? 180,
        is_active: template?.is_active ?? true,
        environment_variables: template?.environment_variables ?? [],
        docker_template:
            template?.docker_template ??
            'services:\n  app:\n    image: vendor/app:1.0.0\n    restart: unless-stopped\n    ports:\n      - "127.0.0.1:{{UPENTRA_PORT}}:80"\n',
    });
    const errors = form.errors as Record<string, string | undefined>;
    const composeProblems = (
        errors.docker_template_list ??
        errors.docker_template ??
        ''
    )
        .split('\n')
        .filter((line) => line !== '');
    const variableError = Object.entries(errors).find(([key]) =>
        key.startsWith('environment_variables'),
    )?.[1];

    const setVariable = (index: number, patch: Partial<TemplateVariable>) =>
        form.setData(
            'environment_variables',
            form.data.environment_variables.map((v, i) =>
                i === index ? { ...v, ...patch } : v,
            ),
        );

    const submit = (event: FormEvent) => {
        event.preventDefault();

        if (template) {
            form.put(`/admin/templates/${template.id}`);
        } else {
            form.post('/admin/templates');
        }
    };

    const field = (
        key: 'name' | 'slug' | 'version' | 'ready_path' | 'description',
        label: string,
        props: { mono?: boolean; disabled?: boolean; hint?: string } = {},
    ) => (
        <div className="grid gap-2">
            <Label htmlFor={key}>{label}</Label>
            <Input
                id={key}
                value={form.data[key]}
                onChange={(e) => form.setData(key, e.target.value)}
                disabled={props.disabled}
                className={props.mono ? 'font-mono text-sm' : undefined}
                spellCheck={false}
            />
            {props.hint ? (
                <p className="text-xs text-muted-foreground">{props.hint}</p>
            ) : null}
            <InputError message={errors[key]} />
        </div>
    );

    const numberField = (
        key: 'web_port' | 'min_ram_mb' | 'ready_timeout',
        label: string,
    ) => (
        <div className="grid gap-2">
            <Label htmlFor={key}>{label}</Label>
            <Input
                id={key}
                type="number"
                value={form.data[key]}
                onChange={(e) => form.setData(key, Number(e.target.value))}
            />
            <InputError message={errors[key]} />
        </div>
    );

    const pageErrors = usePage().props.errors as Record<
        string,
        string | undefined
    >;

    return (
        <>
            <Head title={template ? `Edit ${template.name}` : 'Add template'} />
            <form
                onSubmit={submit}
                className="flex max-w-4xl flex-1 flex-col gap-8 p-6 lg:p-8"
            >
                <div>
                    <h1 className="text-3xl font-semibold tracking-tight">
                        {template ? template.name : 'Add template'}
                    </h1>
                    <p className="mt-1 text-muted-foreground">
                        Saving checks the compose file is safe to run on
                        customers' servers. Existing installs keep the version
                        they were installed with.
                    </p>
                </div>

                {template?.updateAvailable ? (
                    <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border bg-card p-4 text-sm">
                        <p className="max-w-xl text-muted-foreground">
                            This template's file changed since you edited it.
                            Applying the file replaces your edits; existing
                            installs aren't changed until their owners re-apply.
                        </p>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() =>
                                router.post(
                                    `/admin/templates/${template.id}/apply-file`,
                                    {},
                                    {
                                        onBefore: () =>
                                            window.confirm(
                                                'Replace your edits with the template file?',
                                            ),
                                    },
                                )
                            }
                        >
                            Apply file update
                        </Button>
                        <InputError message={pageErrors.file} />
                    </div>
                ) : null}

                <section className="grid gap-5 sm:grid-cols-2">
                    {field('name', 'Name')}
                    {field('slug', 'Slug', {
                        mono: true,
                        disabled: template?.installed,
                        hint: template?.installed
                            ? "Fixed: it's been installed."
                            : 'Used in the marketplace address.',
                    })}
                    <div className="grid gap-2">
                        <Label htmlFor="category">Category</Label>
                        <select
                            id="category"
                            value={form.data.category}
                            onChange={(e) =>
                                form.setData('category', e.target.value)
                            }
                            className={selectClass}
                        >
                            {categories.map((c) => (
                                <option key={c.value} value={c.value}>
                                    {c.label}
                                </option>
                            ))}
                        </select>
                        <InputError message={errors.category} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="icon">Icon</Label>
                        <Input
                            id="icon"
                            list="template-icons"
                            value={form.data.icon}
                            onChange={(e) =>
                                form.setData('icon', e.target.value)
                            }
                            className="font-mono text-sm"
                            spellCheck={false}
                        />
                        <datalist id="template-icons">
                            {Object.keys(TEMPLATE_ICONS).map((name) => (
                                <option key={name} value={name} />
                            ))}
                        </datalist>
                        <p className="text-xs text-muted-foreground">
                            An icon name from the list, or an https:// image
                            address.
                        </p>
                        <InputError message={errors.icon} />
                    </div>
                    <div className="sm:col-span-2">
                        {field('description', 'Description')}
                    </div>
                    {field('version', 'Version', { mono: true })}
                    {numberField('web_port', 'Web port inside the container')}
                    {numberField('min_ram_mb', 'Minimum memory (MB)')}
                    {field('ready_path', 'Ready check path', { mono: true })}
                    {numberField('ready_timeout', 'Ready timeout (seconds)')}
                    <div className="flex items-center gap-2 pt-7">
                        <Checkbox
                            id="is_active"
                            checked={form.data.is_active}
                            onCheckedChange={(checked) =>
                                form.setData('is_active', checked === true)
                            }
                        />
                        <Label htmlFor="is_active">
                            Listed in the marketplace
                        </Label>
                    </div>
                </section>

                <section className="flex flex-col gap-3">
                    <h2 className="text-base font-semibold">Variables</h2>
                    <p className="text-sm text-muted-foreground">
                        Use them in the compose file as {'{{KEY}}'}. Upentra
                        also fills {'{{UPENTRA_PORT}}'}, {'{{UPENTRA_DOMAIN}}'}{' '}
                        and {'{{UPENTRA_URL}}'}.
                    </p>
                    {form.data.environment_variables.length > 0 ? (
                        <ul className="flex flex-col gap-2">
                            {form.data.environment_variables.map((v, index) => (
                                <li
                                    key={index}
                                    className="grid grid-cols-2 items-center gap-2 sm:grid-cols-[10rem_1fr_8rem_7rem_auto_auto]"
                                >
                                    <Input
                                        aria-label={`Key of variable ${index + 1}`}
                                        value={v.key}
                                        placeholder="DB_PASSWORD"
                                        onChange={(e) =>
                                            setVariable(index, {
                                                key: e.target.value
                                                    .toUpperCase()
                                                    .replace(
                                                        /[^A-Z0-9_]/g,
                                                        '_',
                                                    ),
                                            })
                                        }
                                        className="font-mono text-sm"
                                    />
                                    <Input
                                        aria-label={`Label of variable ${index + 1}`}
                                        value={v.label}
                                        placeholder="Label"
                                        onChange={(e) =>
                                            setVariable(index, {
                                                label: e.target.value,
                                            })
                                        }
                                    />
                                    <select
                                        aria-label={`How variable ${index + 1} is set`}
                                        value={v.generate}
                                        onChange={(e) =>
                                            setVariable(index, {
                                                generate: e.target
                                                    .value as TemplateVariable['generate'],
                                            })
                                        }
                                        className={selectClass}
                                    >
                                        <option value="none">Customer</option>
                                        <option value="password">
                                            Password
                                        </option>
                                        <option value="secret">Secret</option>
                                    </select>
                                    <Input
                                        aria-label={`Default of variable ${index + 1}`}
                                        value={v.default ?? ''}
                                        placeholder="Default"
                                        disabled={v.generate !== 'none'}
                                        onChange={(e) =>
                                            setVariable(index, {
                                                default: e.target.value || null,
                                            })
                                        }
                                    />
                                    <label className="flex items-center gap-1.5 text-sm">
                                        <Checkbox
                                            checked={v.required}
                                            onCheckedChange={(checked) =>
                                                setVariable(index, {
                                                    required: checked === true,
                                                })
                                            }
                                        />
                                        Required
                                    </label>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        aria-label={`Remove ${v.key || 'variable'}`}
                                        onClick={() =>
                                            form.setData(
                                                'environment_variables',
                                                form.data.environment_variables.filter(
                                                    (_, i) => i !== index,
                                                ),
                                            )
                                        }
                                    >
                                        <Trash2 className="size-4" />
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    ) : null}
                    <InputError message={variableError} />
                    <div>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() =>
                                form.setData('environment_variables', [
                                    ...form.data.environment_variables,
                                    {
                                        key: '',
                                        label: '',
                                        default: null,
                                        required: true,
                                        generate: 'password',
                                    },
                                ])
                            }
                        >
                            <Plus className="size-4" />
                            Add variable
                        </Button>
                    </div>
                </section>

                <section className="flex flex-col gap-2">
                    <Label
                        htmlFor="docker_template"
                        className="text-base font-semibold"
                    >
                        Compose file
                    </Label>
                    <textarea
                        id="docker_template"
                        value={form.data.docker_template}
                        onChange={(e) =>
                            form.setData('docker_template', e.target.value)
                        }
                        rows={22}
                        spellCheck={false}
                        aria-describedby={
                            composeProblems.length > 0
                                ? 'compose-problems'
                                : undefined
                        }
                        className="rounded-md border bg-card p-3 font-mono text-xs leading-relaxed"
                    />
                    {composeProblems.length > 0 ? (
                        <ul
                            id="compose-problems"
                            role="alert"
                            className="list-disc rounded-lg border border-halt/40 bg-halt/5 py-3 pr-4 pl-8 text-sm text-halt"
                        >
                            {composeProblems.map((problem) => (
                                <li key={problem}>{problem}</li>
                            ))}
                        </ul>
                    ) : null}
                </section>

                <div>
                    <Button disabled={form.processing}>
                        {template ? 'Save template' : 'Add template'}
                    </Button>
                </div>
            </form>
        </>
    );
}

EditTemplate.layout = {
    breadcrumbs: [{ title: 'Marketplace templates', href: '/admin/templates' }],
};
