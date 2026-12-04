import { Form, Head, Link } from '@inertiajs/react';
import { ArrowRight, KeyRound, Link2, ShieldCheck } from 'lucide-react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    type CredentialField,
    ProviderCredentialFields,
} from '@/components/upentra/provider-credential-fields';
import { ProviderMark } from '@/components/upentra/provider-mark';

type ConnectedAccount = {
    ulid: string;
    name: string;
    viaOAuth: boolean;
    servers: number;
};

const tokenHelp: Record<string, string> = {
    digitalocean:
        'In DigitalOcean open API → Tokens and generate a token with read and write scope.',
    hetzner:
        'In your Hetzner Cloud project open Security → API tokens and create a read & write token.',
};

export default function ConnectProvider({
    provider,
    oauth,
    canManage,
    accounts,
}: {
    provider: {
        key: string;
        name: string;
        fields?: CredentialField[];
        monthly?: boolean;
    };
    oauth: boolean;
    canManage: boolean;
    accounts: ConnectedAccount[];
}) {
    const [showToken, setShowToken] = useState(!oauth);
    const multiField = (provider.fields?.length ?? 0) > 1;

    return (
        <>
            <Head title={`Connect ${provider.name}`} />
            <div className="mx-auto flex w-full max-w-3xl flex-1 flex-col gap-8 p-6 lg:p-10">
                <section className="flex flex-col items-center gap-6 rounded-2xl border bg-card px-6 py-10 text-center shadow-2xs">
                    <div className="flex flex-wrap items-center justify-center gap-3">
                        <ProviderMark provider={provider.key} size="lg" />
                        <h1 className="text-2xl font-bold tracking-tight lg:text-3xl">
                            Set up your server with {provider.name}
                        </h1>
                    </div>
                    <p className="max-w-md text-sm text-muted-foreground">
                        Connect Upentra with your {provider.name} account.
                        Servers you create are billed by {provider.name}{' '}
                        directly.
                        {provider.monthly
                            ? ` ${provider.name} bills by the month, not by the hour. Deleting a server cancels it, and ${provider.name} keeps it until the paid month ends.`
                            : ''}
                    </p>

                    {!canManage ? (
                        <p className="rounded-lg border border-dashed bg-muted/30 px-4 py-3 text-sm text-muted-foreground">
                            Only project owners and admins can connect provider
                            accounts.
                        </p>
                    ) : oauth ? (
                        <div className="flex flex-col items-center gap-3">
                            <Button asChild size="lg" className="h-12 px-6 text-base">
                                <a href="/providers/digitalocean/authorize">
                                    <Link2 className="mr-2 size-5" />
                                    Authorize on {provider.name}
                                </a>
                            </Button>
                            <p className="flex items-center gap-1.5 text-xs text-muted-foreground">
                                <ShieldCheck className="size-3.5" />
                                You sign in on {provider.name} and approve
                                access. Upentra never sees your password.
                            </p>
                            {!showToken ? (
                                <button
                                    type="button"
                                    onClick={() => setShowToken(true)}
                                    className="text-xs font-medium text-primary hover:underline"
                                >
                                    Or paste an API token instead
                                </button>
                            ) : null}
                        </div>
                    ) : null}

                    {canManage && showToken ? (
                        <Form
                            action={`/servers/create/provider/${provider.key}`}
                            method="post"
                            className="grid w-full max-w-md gap-4 text-left"
                        >
                            {({ errors, processing }) => (
                                <>
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="name">
                                            Account name
                                        </Label>
                                        <Input
                                            id="name"
                                            name="name"
                                            defaultValue={provider.name}
                                            maxLength={80}
                                            required
                                        />
                                        <InputError message={errors.name} />
                                    </div>
                                    {multiField ? (
                                        <ProviderCredentialFields
                                            type={provider.key}
                                            fields={provider.fields}
                                            errors={errors}
                                            idPrefix="connect"
                                        />
                                    ) : (
                                        <div className="grid gap-1.5">
                                            <Label htmlFor="token">API token</Label>
                                            <Input
                                                id="token"
                                                name="token"
                                                type="password"
                                                autoComplete="off"
                                                required
                                            />
                                            <p className="text-xs text-muted-foreground">
                                                {tokenHelp[provider.key]}
                                            </p>
                                            <InputError message={errors.token} />
                                        </div>
                                    )}
                                    <Button
                                        type="submit"
                                        disabled={processing}
                                        variant={oauth ? 'outline' : 'default'}
                                    >
                                        <KeyRound className="mr-2 size-4" />
                                        {processing
                                            ? multiField
                                                ? 'Checking credentials...'
                                                : 'Checking token...'
                                            : multiField
                                              ? 'Connect account'
                                              : 'Connect with token'}
                                    </Button>
                                </>
                            )}
                        </Form>
                    ) : null}
                </section>

                {accounts.length > 0 ? (
                    <section className="flex flex-col gap-3">
                        <h2 className="text-sm font-semibold">
                            Connected {provider.name} accounts
                        </h2>
                        <ul className="divide-y rounded-xl border bg-card">
                            {accounts.map((account) => (
                                <li
                                    key={account.ulid}
                                    className="flex flex-wrap items-center justify-between gap-3 px-4 py-3"
                                >
                                    <div>
                                        <div className="font-medium">
                                            {account.name}
                                        </div>
                                        <div className="text-xs text-muted-foreground">
                                            {account.viaOAuth
                                                ? 'Authorized with OAuth'
                                                : multiField
                                                  ? 'API credentials'
                                                  : 'API token'}{' '}
                                            · {account.servers} server
                                            {account.servers === 1 ? '' : 's'}
                                        </div>
                                    </div>
                                    <Button asChild size="sm" variant="outline">
                                        <Link
                                            href={`/servers/create?mode=own_provider&account=${account.ulid}`}
                                        >
                                            Create a server
                                            <ArrowRight className="ml-1.5 size-3.5" />
                                        </Link>
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    </section>
                ) : null}

                <div className="flex items-center justify-between gap-4">
                    <Button asChild variant="outline">
                        <Link href="/servers/create/provider">Back</Link>
                    </Button>
                    <div className="flex w-56 flex-col items-center gap-1.5">
                        <div className="h-1.5 w-full overflow-hidden rounded-full bg-muted">
                            <div className="h-full w-2/3 rounded-full bg-emerald-500" />
                        </div>
                        <span className="text-xs text-muted-foreground">
                            Step 2 of 3
                        </span>
                    </div>
                </div>
            </div>
        </>
    );
}

ConnectProvider.layout = {
    breadcrumbs: [
        { title: 'Servers', href: '/servers' },
        { title: 'Add server', href: '/servers/create' },
        { title: 'Choose provider', href: '/servers/create/provider' },
    ],
};
