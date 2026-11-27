import { Head, Link, router, useForm } from '@inertiajs/react';
import { type FormEvent, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Rule = {
    ulid: string;
    scope: string;
    providerType: string | null;
    sizeSlug: string | null;
    type: string;
    value: string;
    label: string;
};
type PreviewRow = {
    provider: string;
    size: string;
    cost: string;
    rule: string | null;
    price: string | null;
    hourly: string | null;
    margin: string | null;
    marginPercent: string | null;
};

const SELECT =
    'h-9 rounded-md border border-input bg-transparent px-3 text-sm shadow-xs focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none';

function RuleRow({ rule }: { rule: Rule }) {
    const [editing, setEditing] = useState(false);
    const editForm = useForm({
        type: rule.type,
        value: rule.value,
    });

    const save = (event: FormEvent) => {
        event.preventDefault();
        editForm.put(`/admin/markup/${rule.ulid}`, {
            preserveScroll: true,
            onSuccess: () => setEditing(false),
        });
    };

    if (editing) {
        return (
            <li className="px-4 py-3">
                <form
                    onSubmit={save}
                    className="flex flex-wrap items-end gap-3"
                >
                    <span className="mr-auto text-sm font-medium">
                        {rule.label}
                    </span>
                    <div className="grid gap-1">
                        <Label
                            htmlFor={`edit-type-${rule.ulid}`}
                            className="text-xs"
                        >
                            Markup
                        </Label>
                        <select
                            id={`edit-type-${rule.ulid}`}
                            className={SELECT}
                            value={editForm.data.type}
                            onChange={(e) =>
                                editForm.setData('type', e.target.value)
                            }
                        >
                            <option value="percent">Percent</option>
                            <option value="fixed">Fixed $ a month</option>
                        </select>
                    </div>
                    <div className="grid gap-1">
                        <Label
                            htmlFor={`edit-value-${rule.ulid}`}
                            className="text-xs"
                        >
                            {editForm.data.type === 'percent'
                                ? 'Percent'
                                : 'Dollars'}
                        </Label>
                        <Input
                            id={`edit-value-${rule.ulid}`}
                            inputMode="decimal"
                            className="w-28"
                            value={editForm.data.value}
                            onChange={(e) =>
                                editForm.setData('value', e.target.value)
                            }
                        />
                    </div>
                    <Button size="sm" disabled={editForm.processing}>
                        Save
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        onClick={() => {
                            editForm.reset();
                            editForm.clearErrors();
                            setEditing(false);
                        }}
                    >
                        Cancel
                    </Button>
                    <div className="w-full">
                        <InputError
                            message={
                                editForm.errors.type ?? editForm.errors.value
                            }
                        />
                    </div>
                </form>
            </li>
        );
    }

    return (
        <li className="flex items-center justify-between gap-3 px-4 py-2">
            <span>{rule.label}</span>
            <div className="flex items-center gap-1">
                <Button
                    size="sm"
                    variant="ghost"
                    onClick={() => setEditing(true)}
                >
                    Edit
                </Button>
                <Button
                    size="sm"
                    variant="ghost"
                    className="text-destructive"
                    onClick={() => {
                        if (
                            window.confirm(
                                `Remove "${rule.label}"? New servers use the next matching rule.`,
                            )
                        ) {
                            router.delete(`/admin/markup/${rule.ulid}`, {
                                preserveScroll: true,
                            });
                        }
                    }}
                >
                    Remove
                </Button>
            </div>
        </li>
    );
}

export default function AdminMarkup({
    rules,
    preview,
    providers,
    sizes,
    managedEnabled = true,
    platformProvidersCount = 0,
    lastCatalogSync = null,
}: {
    rules: Rule[];
    preview: PreviewRow[];
    providers: { value: string; label: string }[];
    sizes: { providerType: string; slug: string; name: string }[];
    managedEnabled?: boolean;
    platformProvidersCount?: number;
    lastCatalogSync?: string | null;
}) {
    const form = useForm({
        scope: 'global',
        provider_type: '',
        size_slug: '',
        type: 'percent',
        value: '',
    });
    const [syncing, setSyncing] = useState(false);
    const hasGlobal = rules.some((r) => r.scope === 'global');

    const add = (event: FormEvent) => {
        event.preventDefault();
        form.post('/admin/markup', {
            preserveScroll: true,
            onSuccess: () => form.reset('value'),
        });
    };

    const syncCatalog = () => {
        setSyncing(true);
        router.post(
            '/admin/providers/sync',
            {},
            {
                preserveScroll: true,
                onFinish: () => setSyncing(false),
            },
        );
    };

    return (
        <>
            <Head title="Markup" />
            <div className="flex flex-1 flex-col gap-8 p-6 lg:p-8">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h1 className="text-3xl font-semibold tracking-tight">
                            Managed server markup
                        </h1>
                        <p className="mt-1 max-w-prose text-muted-foreground">
                            Customers pay the provider&apos;s monthly cost plus
                            this markup. The most specific rule wins: a size,
                            then a provider, then everything. Existing servers
                            keep the price they were created at.
                        </p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <Button
                            variant="outline"
                            disabled={syncing}
                            onClick={syncCatalog}
                        >
                            {syncing
                                ? 'Syncing…'
                                : 'Sync catalog & pricing'}
                        </Button>
                        <Button variant="ghost" asChild>
                            <Link href="/admin/servers?mode=managed">
                                Managed servers
                            </Link>
                        </Button>
                    </div>
                </div>

                {!managedEnabled ? (
                    <div
                        role="alert"
                        className="max-w-3xl rounded-lg border border-caution/50 bg-caution/10 p-4 text-sm"
                    >
                        Managed servers mode is currently turned off in{' '}
                        <Link
                            href="/admin/settings"
                            className="font-medium underline"
                        >
                            Platform settings
                        </Link>
                        .
                    </div>
                ) : null}

                {platformProvidersCount === 0 ? (
                    <div
                        role="alert"
                        className="max-w-3xl rounded-lg border border-caution/50 bg-caution/10 p-4 text-sm"
                    >
                        No platform provider API tokens are connected yet.{' '}
                        <Link
                            href="/admin/providers"
                            className="font-medium underline"
                        >
                            Connect a provider account
                        </Link>{' '}
                        to provision managed servers and sync pricing.
                    </div>
                ) : null}

                {!hasGlobal ? (
                    <div
                        role="alert"
                        className="max-w-3xl rounded-lg border border-caution/50 bg-caution/10 p-4"
                    >
                        Managed servers aren&apos;t on sale until there is a
                        rule for everything.
                    </div>
                ) : null}

                <section
                    aria-labelledby="rules"
                    className="flex max-w-3xl flex-col gap-3"
                >
                    <h2 id="rules" className="text-base font-semibold">
                        Rules
                    </h2>
                    {rules.length === 0 ? (
                        <p className="text-muted-foreground">No rules yet.</p>
                    ) : (
                        <ul className="divide-y rounded-lg border bg-card">
                            {rules.map((rule) => (
                                <RuleRow key={rule.ulid} rule={rule} />
                            ))}
                        </ul>
                    )}
                    <form
                        onSubmit={add}
                        className="flex flex-wrap items-end gap-3 rounded-lg border bg-card p-4"
                    >
                        <div className="grid gap-1.5">
                            <Label htmlFor="scope">Applies to</Label>
                            <select
                                id="scope"
                                className={SELECT}
                                value={form.data.scope}
                                onChange={(e) =>
                                    form.setData('scope', e.target.value)
                                }
                            >
                                <option value="global">Everything</option>
                                <option value="provider">One provider</option>
                                <option value="provider_size">One size</option>
                            </select>
                        </div>
                        {form.data.scope !== 'global' ? (
                            <div className="grid gap-1.5">
                                <Label htmlFor="provider">Provider</Label>
                                <select
                                    id="provider"
                                    className={SELECT}
                                    value={form.data.provider_type}
                                    onChange={(e) =>
                                        form.setData({
                                            ...form.data,
                                            provider_type: e.target.value,
                                            size_slug: '',
                                        })
                                    }
                                >
                                    <option value="">Choose…</option>
                                    {providers.map((p) => (
                                        <option key={p.value} value={p.value}>
                                            {p.label}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        ) : null}
                        {form.data.scope === 'provider_size' ? (
                            <div className="grid gap-1.5">
                                <Label htmlFor="size">Size</Label>
                                <select
                                    id="size"
                                    className={SELECT}
                                    value={form.data.size_slug}
                                    onChange={(e) =>
                                        form.setData(
                                            'size_slug',
                                            e.target.value,
                                        )
                                    }
                                >
                                    <option value="">Choose…</option>
                                    {sizes
                                        .filter(
                                            (s) =>
                                                s.providerType ===
                                                form.data.provider_type,
                                        )
                                        .map((s) => (
                                            <option key={s.slug} value={s.slug}>
                                                {s.name}
                                            </option>
                                        ))}
                                </select>
                            </div>
                        ) : null}
                        <div className="grid gap-1.5">
                            <Label htmlFor="type">Markup</Label>
                            <select
                                id="type"
                                className={SELECT}
                                value={form.data.type}
                                onChange={(e) =>
                                    form.setData('type', e.target.value)
                                }
                            >
                                <option value="percent">Percent</option>
                                <option value="fixed">Fixed $ a month</option>
                            </select>
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="value">
                                {form.data.type === 'percent'
                                    ? 'Percent'
                                    : 'Dollars'}
                            </Label>
                            <Input
                                id="value"
                                inputMode="decimal"
                                className="w-28"
                                value={form.data.value}
                                onChange={(e) =>
                                    form.setData('value', e.target.value)
                                }
                            />
                        </div>
                        <Button disabled={form.processing}>Add rule</Button>
                        <div className="w-full">
                            <InputError
                                message={
                                    form.errors.scope ??
                                    form.errors.provider_type ??
                                    form.errors.size_slug ??
                                    form.errors.value
                                }
                            />
                        </div>
                    </form>
                </section>

                <section
                    aria-labelledby="preview"
                    className="flex flex-col gap-3"
                >
                    <div className="flex items-baseline justify-between gap-4 max-w-5xl">
                        <h2 id="preview" className="text-base font-semibold">
                            What customers pay
                        </h2>
                        {lastCatalogSync ? (
                            <span className="text-xs text-muted-foreground">
                                Catalog updated {lastCatalogSync}
                            </span>
                        ) : null}
                    </div>
                    <div className="max-w-5xl overflow-x-auto rounded-lg border bg-card">
                        <table className="w-full text-sm">
                            <thead className="text-left text-xs text-muted-foreground">
                                <tr className="border-b">
                                    <th
                                        scope="col"
                                        className="px-4 py-2 font-medium"
                                    >
                                        Provider
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-4 py-2 font-medium"
                                    >
                                        Size
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-4 py-2 text-right font-medium"
                                    >
                                        Provider cost
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-4 py-2 font-medium"
                                    >
                                        Rule
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-4 py-2 text-right font-medium"
                                    >
                                        Customer price
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-4 py-2 text-right font-medium"
                                    >
                                        Margin
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {preview.map((row) => (
                                    <tr key={`${row.provider}-${row.size}`}>
                                        <td className="px-4 py-2">
                                            {row.provider}
                                        </td>
                                        <td className="px-4 py-2">
                                            {row.size}
                                        </td>
                                        <td className="px-4 py-2 text-right tabular-nums">
                                            ${row.cost}
                                        </td>
                                        <td className="px-4 py-2 text-muted-foreground">
                                            {row.rule ?? 'No rule'}
                                        </td>
                                        <td className="px-4 py-2 text-right tabular-nums">
                                            {row.price === null
                                                ? 'Not on sale'
                                                : `$${row.price} / month · $${row.hourly} / hour`}
                                        </td>
                                        <td className="px-4 py-2 text-right tabular-nums text-muted-foreground">
                                            {row.margin === null
                                                ? '—'
                                                : `+$${row.margin} (${row.marginPercent}%)`}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </section>
            </div>
        </>
    );
}
