import { router, usePage } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import type { EnvVariable } from '@/types/apps';

type Row = { id: number; key: string; value: string | null; masked: boolean };

let nextId = 0;

/**
 * Production environment variables. Values arrive masked for people who can't change
 * them; a masked row is sent back as null, which keeps the stored value.
 */
export function EnvEditor({
    appUlid,
    variables,
    canEdit,
}: {
    appUlid: string;
    variables: EnvVariable[];
    canEdit: boolean;
}) {
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const [rows, setRows] = useState<Row[]>(() =>
        variables.map((v) => ({ id: nextId++, ...v })),
    );
    const [saving, setSaving] = useState(false);

    const update = (id: number, patch: Partial<Row>) =>
        setRows((current) =>
            current.map((row) => (row.id === id ? { ...row, ...patch } : row)),
        );

    const save = () =>
        router.put(
            `/apps/${appUlid}/environment`,
            {
                variables: rows
                    .filter((row) => row.key.trim() !== '')
                    .map((row) => ({
                        key: row.key.trim(),
                        value: row.masked ? null : (row.value ?? ''),
                    })),
            },
            {
                preserveScroll: true,
                onStart: () => setSaving(true),
                onFinish: () => setSaving(false),
            },
        );

    const firstError = Object.entries(errors).find(([field]) =>
        field.startsWith('variables'),
    )?.[1];

    return (
        <div className="flex max-w-4xl flex-col gap-4">
            <p className="text-muted-foreground">
                Written to the app's .env on the server at the next deploy.
                Values are encrypted and never shown in deploy output.
            </p>
            {rows.length === 0 ? (
                <p className="rounded-lg border border-dashed p-4 text-muted-foreground">
                    No variables yet.
                </p>
            ) : (
                <ul className="flex flex-col gap-2">
                    {rows.map((row, index) => (
                        <li
                            key={row.id}
                            className="grid grid-cols-[minmax(0,14rem)_minmax(0,1fr)_auto] items-center gap-2"
                        >
                            <Input
                                aria-label={`Name of variable ${index + 1}`}
                                value={row.key}
                                onChange={(e) =>
                                    update(row.id, {
                                        key: e.target.value
                                            .toUpperCase()
                                            .replace(/[^A-Z0-9_]/g, '_'),
                                    })
                                }
                                disabled={!canEdit}
                                placeholder="DB_PASSWORD"
                                className="font-mono text-sm"
                                spellCheck={false}
                            />
                            {row.masked ? (
                                <div className="flex h-9 items-center gap-2 rounded-md border border-dashed px-3 text-sm text-muted-foreground">
                                    <span aria-hidden>••••••••</span>
                                    <span className="sr-only">Hidden</span>
                                    {canEdit ? (
                                        <button
                                            type="button"
                                            onClick={() =>
                                                update(row.id, {
                                                    masked: false,
                                                    value: '',
                                                })
                                            }
                                            className="ml-auto text-xs underline"
                                        >
                                            Replace
                                        </button>
                                    ) : null}
                                </div>
                            ) : (
                                <Input
                                    aria-label={`Value of ${row.key || `variable ${index + 1}`}`}
                                    value={row.value ?? ''}
                                    onChange={(e) =>
                                        update(row.id, {
                                            value: e.target.value,
                                        })
                                    }
                                    disabled={!canEdit}
                                    className="font-mono text-sm"
                                    spellCheck={false}
                                    autoComplete="off"
                                />
                            )}
                            {canEdit ? (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    aria-label={`Remove ${row.key || 'variable'}`}
                                    onClick={() =>
                                        setRows((current) =>
                                            current.filter(
                                                (r) => r.id !== row.id,
                                            ),
                                        )
                                    }
                                >
                                    <Trash2 className="size-4" />
                                </Button>
                            ) : (
                                <span />
                            )}
                        </li>
                    ))}
                </ul>
            )}
            <InputError message={firstError} />
            {canEdit ? (
                <div className="flex gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() =>
                            setRows((current) => [
                                ...current,
                                {
                                    id: nextId++,
                                    key: '',
                                    value: '',
                                    masked: false,
                                },
                            ])
                        }
                    >
                        <Plus className="size-4" />
                        Add variable
                    </Button>
                    <Button type="button" onClick={save} disabled={saving}>
                        Save variables
                    </Button>
                </div>
            ) : null}
        </div>
    );
}
