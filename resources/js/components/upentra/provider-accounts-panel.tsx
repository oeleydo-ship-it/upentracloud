import { Form, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { EmptyState } from '@/components/upentra/empty-state';
import {
    type CredentialField,
    credentialsVerb,
    ProviderCredentialFields,
} from '@/components/upentra/provider-credential-fields';

export type ProviderAccount = {
    ulid: string;
    name: string;
    type: string;
    typeLabel: string;
    lastValidatedAt: string | null;
    servers: number;
};

export type ProviderTypeOption = {
    value: string;
    label: string;
    fields?: CredentialField[];
    monthly?: boolean;
};

/** List + add form for provider accounts, used by team settings and super admin. */
export function ProviderAccountsPanel({
    accounts,
    types,
    baseUrl,
    canManage,
    emptyDescription,
}: {
    accounts: ProviderAccount[];
    types: ProviderTypeOption[];
    baseUrl: string;
    canManage: boolean;
    emptyDescription: string;
}) {
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const [selectedType, setSelectedType] = useState(types[0]?.value ?? '');
    const selected = types.find((t) => t.value === selectedType);

    return (
        <div className="flex max-w-4xl flex-col gap-8">
            {accounts.length === 0 ? (
                <EmptyState
                    title="No provider accounts yet"
                    description={emptyDescription}
                />
            ) : (
                <table className="w-full border-y bg-card text-left">
                    <thead className="text-muted-foreground">
                        <tr className="border-b">
                            <th className="px-3 py-2 font-medium">Name</th>
                            <th className="px-3 py-2 font-medium">Provider</th>
                            <th className="px-3 py-2 font-medium">Servers</th>
                            <th className="px-3 py-2">
                                <span className="sr-only">Actions</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {accounts.map((account) => (
                            <tr
                                key={account.ulid}
                                className="border-b last:border-0"
                            >
                                <td className="px-3 py-2.5 font-medium">
                                    {account.name}
                                </td>
                                <td className="px-3 py-2.5">
                                    {account.typeLabel}
                                </td>
                                <td className="px-3 py-2.5 text-muted-foreground">
                                    {account.servers}
                                </td>
                                <td className="px-3 py-2.5 text-right">
                                    {canManage ? (
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            className="text-destructive"
                                            onClick={() => {
                                                if (
                                                    confirm(
                                                        `Remove ${account.name}? Upentra will stop using its API credentials.`,
                                                    )
                                                ) {
                                                    router.delete(
                                                        `${baseUrl}/${account.ulid}`,
                                                        {
                                                            preserveScroll: true,
                                                        },
                                                    );
                                                }
                                            }}
                                        >
                                            Remove
                                        </Button>
                                    ) : null}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            )}
            {errors.account ? <InputError message={errors.account} /> : null}

            {canManage ? (
                <section
                    aria-labelledby="connect-provider"
                    className="space-y-4"
                >
                    <h2 id="connect-provider" className="text-xl font-semibold">
                        Connect a provider
                    </h2>
                    <Form
                        action={baseUrl}
                        method="post"
                        resetOnSuccess
                        options={{ preserveScroll: true }}
                        className="grid gap-4 rounded-lg border bg-card p-5 sm:grid-cols-2"
                    >
                        {({ processing, errors: formErrors }) => (
                            <>
                                <div className="grid gap-2">
                                    <Label htmlFor="provider-type">
                                        Provider
                                    </Label>
                                    <select
                                        id="provider-type"
                                        name="type"
                                        value={selectedType}
                                        onChange={(event) =>
                                            setSelectedType(event.target.value)
                                        }
                                        className="h-9 rounded-md border border-input bg-card px-2"
                                    >
                                        {types.map((type) => (
                                            <option
                                                key={type.value}
                                                value={type.value}
                                            >
                                                {type.label}
                                            </option>
                                        ))}
                                    </select>
                                    <InputError message={formErrors.type} />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="provider-name">Name</Label>
                                    <Input
                                        id="provider-name"
                                        name="name"
                                        required
                                        maxLength={80}
                                        placeholder="Production account"
                                    />
                                    <InputError message={formErrors.name} />
                                </div>
                                <ProviderCredentialFields
                                    key={selectedType}
                                    type={selectedType}
                                    fields={selected?.fields}
                                    errors={formErrors}
                                />
                                {selected?.monthly ? (
                                    <p className="text-xs text-muted-foreground sm:col-span-2">
                                        {selected.label} bills servers by the
                                        month, not by the hour. Deleting a
                                        server cancels it, and{' '}
                                        {selected.label} keeps it until the
                                        paid month ends.
                                    </p>
                                ) : null}
                                <div className="sm:col-span-2">
                                    <Button disabled={processing}>
                                        {processing
                                            ? `Checking ${credentialsVerb(selected?.fields)}…`
                                            : 'Connect provider'}
                                    </Button>
                                </div>
                            </>
                        )}
                    </Form>
                </section>
            ) : null}
        </div>
    );
}
